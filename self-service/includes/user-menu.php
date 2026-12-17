<?php
/**
 * Self-Service Portal - User Menu (Avatar + Dropdown + Modals)
 * Include this in the portal-header of every authenticated page.
 * Requires $ss_user_name to be set (from auth.php).
 */

// Extract initials from user name
$_um_parts = explode(' ', trim($ss_user_name));
$_um_initials = strtoupper(substr($_um_parts[0], 0, 1));
if (count($_um_parts) > 1) {
    $_um_initials .= strtoupper(substr(end($_um_parts), 0, 1));
}

/**
 * Does this portal user also have an active analyst account? If so the menu
 * offers a way back to the analyst console (discussion #155, contributed by
 * Santhosh Srinivasan). The mirror of the portal link in includes/waffle-menu.php
 * (#81). Matching on email is fine here: it only shows a link, and signing in
 * on the other side still goes through that side's own login.
 */
$__hasAnalystAccount = !empty($_SESSION['analyst_id']);
if (!$__hasAnalystAccount && !empty($ss_user_email)) {
    try {
        if (!function_exists('connectToDatabase')) {
            require_once __DIR__ . '/../../includes/functions.php';
        }
        $__aa = connectToDatabase()->prepare(
            "SELECT 1 FROM analysts WHERE LOWER(email) = LOWER(?) AND is_active = 1 LIMIT 1"
        );
        $__aa->execute([$ss_user_email]);
        $__hasAnalystAccount = (bool)$__aa->fetchColumn();
    } catch (Throwable) {
        $__hasAnalystAccount = false;
    }
}
?>
<style>
    /* Avatar & User Menu */
    .portal-user { position: relative; }

    .ss-user-avatar {
        width: 34px;
        height: 34px;
        border-radius: 50%;
        background: #1565c0;
        color: #fff;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: var(--font-size-md, 13px);
        font-weight: 600;
        cursor: pointer;
        border: 2px solid rgba(255,255,255,0.3);
        transition: border-color 0.15s;
        user-select: none;
    }
    .ss-user-avatar:hover { border-color: rgba(255,255,255,0.6); }

    .ss-menu-overlay {
        position: fixed;
        top: 0; left: 0; right: 0; bottom: 0;
        z-index: 1099;
        display: none;
    }
    .ss-menu-overlay.active { display: block; }

    .ss-user-menu {
        position: absolute;
        top: 100%;
        right: 0;
        margin-top: var(--space-2, 8px);
        background: var(--surface, #fff);
        border-radius: var(--radius-lg, 8px);
        box-shadow: 0 6px 30px rgba(0,0,0,0.25);
        min-width: 240px;
        z-index: 1100;
        display: none;
        overflow: hidden;
    }
    .ss-user-menu.active { display: block; }

    .ss-menu-header {
        padding: var(--space-4, 16px);
        border-bottom: 1px solid var(--border-soft, #eee);
    }
    /* 🔴 These three had to move WITH the surface above them, not after it.
       Theming `.ss-user-menu`'s background and leaving the text at #333 is
       dark-on-dark — a worse bug than the one being fixed, and invisible to
       anyone testing in light mode. */
    .ss-menu-name {
        font-size: var(--font-size-lg, 14px);
        font-weight: 600;
        color: var(--text, #333);
    }
    .ss-menu-email {
        font-size: var(--font-size-sm, 12px);
        color: var(--text-dim, #999);
        margin-top: 2px;
    }

    .ss-menu-item {
        display: flex;
        align-items: center;
        gap: 10px;
        padding: 11px var(--space-4, 16px);
        cursor: pointer;
        font-size: var(--font-size-md, 13px);
        color: var(--text, #333);
        transition: background 0.15s;
        border: none;
        background: none;
        width: 100%;
        text-align: left;
    }
    .ss-menu-item:hover { background: var(--surface-hover, #f5f5f5); }
    .ss-menu-item svg { width: 16px; height: 16px; color: var(--text-muted, #666); flex-shrink: 0; }
    .ss-menu-divider { height: 1px; background: var(--border-soft, #eee); margin: 0; }
    .ss-menu-item.logout-item { color: var(--danger-accent, #d32f2f); }
    .ss-menu-item.logout-item svg { color: var(--danger-accent, #d32f2f); }

    .ss-mfa-badge {
        margin-left: auto;
        font-size: var(--font-size-xs, 11px);
        font-weight: 600;
        padding: 2px 6px;
        border-radius: 3px;
    }
    .ss-mfa-badge.enabled { background: var(--success-bg, #e8f5e9); color: var(--success-text, #2e7d32); }
    .ss-mfa-badge.disabled { background: var(--surface-hover, #f5f5f5); color: var(--text-dim, #999); }

    /* Account modals */
    .ss-modal {
        position: fixed;
        top: 0; left: 0; right: 0; bottom: 0;
        background: rgba(0,0,0,0.5);
        z-index: 2000;
        display: none;
        align-items: center;
        justify-content: center;
    }
    .ss-modal.active { display: flex; }
    .ss-modal-box {
        background: var(--surface, #fff);
        border-radius: var(--radius-lg, 8px);
        width: 90%;
        max-width: 460px;
        max-height: 90vh;
        overflow-y: auto;
        box-shadow: 0 8px 30px rgba(0,0,0,0.2);
    }
    .ss-modal-header {
        padding: var(--space-5, 20px) var(--space-6, 24px);
        border-bottom: 1px solid var(--border, #e0e0e0);
        font-size: var(--font-size-2xl, 18px);
        font-weight: 600;
        color: var(--text, #333);
        display: flex;
        align-items: center;
        justify-content: space-between;
    }
    .ss-modal-close {
        background: none;
        border: none;
        cursor: pointer;
        padding: var(--space-1, 4px);
        color: var(--text-dim, #999);
        font-size: var(--font-size-3xl, 20px);
        line-height: 1;
    }
    .ss-modal-close:hover { color: var(--text, #333); }
    .ss-modal-body { padding: var(--space-6, 24px); }

    /* Appearance picker — the portal's equivalent of the analyst waffle-menu
       palette swatches. Swatch colours are literal on purpose: they must show
       what each palette LOOKS like, so they can't come from the active theme. */
    .ss-theme-picker { display: flex; gap: 10px; flex-wrap: wrap; }
    .ss-theme-option {
        display: flex;
        align-items: center;
        gap: var(--space-2, 8px);
        padding: var(--space-2, 8px) 14px;
        border: 1px solid var(--border, #d1d5db);
        border-radius: var(--radius-md, 6px);
        background: var(--surface, #fff);
        color: var(--text, #333);
        font-size: var(--font-size-md, 13px);
        font-weight: 500;
        cursor: pointer;
        transition: border-color .15s, box-shadow .15s;
    }
    .ss-theme-option:hover { border-color: var(--ss-accent, #10b981); }
    .ss-theme-option.selected {
        border-color: var(--ss-accent, #10b981);
        box-shadow: 0 0 0 2px var(--ss-accent-soft, #d1fae5);
    }
    .ss-theme-swatch {
        width: 18px; height: 18px; border-radius: var(--radius-sm, 4px);
        border: 1px solid rgba(0,0,0,.15);
        display: inline-block;
    }
    .ss-theme-swatch-default { background: linear-gradient(135deg, #ffffff 50%, #f3f4f6 50%); }
    .ss-theme-swatch-dark    { background: linear-gradient(135deg, #1f2937 50%, #111827 50%); }
    .ss-modal-footer {
        padding: var(--space-4, 16px) var(--space-6, 24px);
        border-top: 1px solid var(--border, #e0e0e0);
        display: flex;
        gap: 10px;
        justify-content: flex-end;
    }

    .ss-form-group { margin-bottom: var(--space-4, 16px); }
    .ss-form-label {
        display: block;
        margin-bottom: 6px;
        font-weight: 500;
        color: var(--text, #333);
        font-size: var(--font-size-md, 13px);
    }
    .ss-form-input {
        width: 100%;
        padding: 10px var(--space-3, 12px);
        border: 1px solid var(--border, #ddd);
        border-radius: var(--radius-sm, 4px);
        font-size: var(--font-size-md, 13px);
        font-family: inherit;
        background: var(--surface, #fff);
        color: var(--text, #333);
    }
    .ss-form-input:focus { outline: none; border-color: var(--accent, #0078d4); }
    /* A locked field must LOOK locked. Without this a directory-owned detail
       rendered exactly like an editable one - most visibly in the dark theme -
       and the only clue was the note above it. */
    .ss-form-input:disabled {
        background: var(--surface-2, #f0f0f0);
        color: var(--text-muted, #777);
        border-style: dashed;
        cursor: not-allowed;
        opacity: .75;
    }
    .ss-form-hint {
        font-size: var(--font-size-xs, 11px);
        color: var(--text-dim, #999);
        margin-top: var(--space-1, 4px);
    }

    .ss-btn {
        padding: 9px 18px;
        border: none;
        border-radius: var(--radius-sm, 4px);
        cursor: pointer;
        font-size: var(--font-size-md, 13px);
        font-weight: 500;
        transition: all 0.15s;
    }
    .ss-btn-primary { background: #0078d4; color: #fff; }
    .ss-btn-primary:hover { background: #005a9e; }
    .ss-btn-secondary { background: var(--surface-3, #e0e0e0); color: var(--text, #333); border: 1px solid var(--border, #d0d0d0); }
    .ss-btn-secondary:hover { background: var(--surface-hover, #d0d0d0); }
    .ss-btn-danger { background: var(--surface, #fff); color: var(--danger-accent, #d32f2f); border: 1px solid var(--danger-accent, #d32f2f); }
    .ss-btn-danger:hover { background: var(--danger-bg, #ffebee); }
    .ss-btn:disabled { opacity: 0.5; cursor: not-allowed; }

    .ss-msg {
        padding: 10px 14px;
        border-radius: var(--radius-sm, 4px);
        font-size: var(--font-size-md, 13px);
        margin-bottom: var(--space-4, 16px);
        display: none;
    }
    .ss-msg.success { display: block; background: var(--success-bg, #e8f5e9); color: var(--success-text, #2e7d32); border: 1px solid var(--success-border, #c8e6c9); }
    .ss-msg.error { display: block; background: var(--danger-bg, #ffebee); color: var(--danger-text, #c62828); border: 1px solid var(--danger-border, #ffcdd2); }
    /* 🔴 The base `.ss-msg` is `display: none`, so a message needs a VARIANT or
       it is invisible with its text sitting in the DOM. The directory-managed
       note had no variant: 135 characters of explanation, `offsetHeight: 0`,
       and four greyed-out boxes with nothing saying why. Worse, the harness
       that "proved" it visible checked `style.display !== 'none'` — the INLINE
       style, which is true the instant you clear it, whatever the stylesheet
       does next. 🔑 Assert the COMPUTED display and a real box height.
       Tinted like its analyst twin, and not the amber warning palette: nothing
       is wrong, the details simply belong to the directory. */
    .ss-msg.info {
        display: block;
        background: var(--accent-soft, #e8f4fd);
        color: var(--text, #333);
        border: 1px solid var(--border, #e0e0e0);
        border-left: 3px solid var(--accent, #0078d4);
    }

    /* MFA specific */
    .ss-mfa-status-card {
        padding: var(--space-4, 16px);
        border-radius: var(--radius-md, 6px);
        margin-bottom: var(--space-4, 16px);
    }
    /* ⚠️ The MFA modal shares `.ss-modal-box` with the account modal, so
       theming that box's background made every hardcoded dark colour in here
       dark-on-dark. These had to be done in the same pass, not left for later. */
    .ss-mfa-status-card.enabled { background: var(--success-bg, #e8f5e9); border: 1px solid var(--success-border, #c8e6c9); }
    .ss-mfa-status-card.not-enabled { background: var(--surface-3, #f5f5f5); border: 1px solid var(--border, #e0e0e0); }
    .ss-mfa-status-title { font-size: var(--font-size-lg, 14px); font-weight: 600; margin-bottom: var(--space-1, 4px); color: var(--text, #333); }
    .ss-mfa-status-desc { font-size: var(--font-size-sm, 12px); color: var(--text-muted, #666); }

    /* 🔴 The QR code stays on a WHITE plate in both themes, deliberately. A QR
       is read by a phone camera, and inverting it — or floating dark modules on
       a dark surface — is how you get a code that will not scan. The white is
       the quiet zone, not decoration. */
    .ss-qr-container {
        text-align: center;
        padding: var(--space-4, 16px);
        background: #fff;
        border: 1px solid var(--border, #eee);
        border-radius: var(--radius-md, 6px);
        margin-bottom: var(--space-4, 16px);
    }
    .ss-qr-container img { image-rendering: pixelated; }
    .ss-secret-display { text-align: center; margin-bottom: var(--space-4, 16px); }
    .ss-secret-display code {
        background: var(--surface-3, #f5f5f5);
        color: var(--text, #333);
        padding: var(--space-2, 8px) 14px;
        border-radius: var(--radius-sm, 4px);
        font-size: var(--font-size-lg, 14px);
        font-family: 'Consolas', monospace;
        letter-spacing: 2px;
        user-select: all;
    }
    .ss-secret-display p { font-size: var(--font-size-xs, 11px); color: var(--text-dim, #999); margin-top: 6px; }
    .ss-verify-row { display: flex; gap: 10px; align-items: flex-end; }
    .ss-verify-row .ss-form-group { flex: 1; margin-bottom: 0; }
    .ss-otp-input {
        font-size: var(--font-size-2xl, 18px);
        letter-spacing: 6px;
        text-align: center;
        font-family: 'Consolas', monospace;
    }

    /* ── Phone ──────────────────────────────────────────────────────────────
     * iOS zooms into any field under 16px and stays zoomed. These live here
     * rather than in self-service.css because this component's <style> is
     * included in the BODY, after that stylesheet in the <head> — so a rule
     * there at equal specificity would lose on document order and do nothing.
     * The component owns its own styles; this keeps that true on a phone. */
    @media (max-width: 768px) {
        .ss-form-input { font-size: var(--font-size-xl, 16px); min-height: 44px; }
        .ss-menu-item  { min-height: 44px; }
    }
</style>

<div class="portal-user">
    <div class="ss-menu-overlay" id="ssMenuOverlay" onclick="ssCloseMenu()"></div>
    <div class="ss-user-avatar" onclick="ssToggleMenu()" title="<?php echo htmlspecialchars($ss_user_name); ?>">
        <?php echo htmlspecialchars($_um_initials); ?>
    </div>
    <div class="ss-user-menu" id="ssUserMenu">
        <div class="ss-menu-header">
            <div class="ss-menu-name"><?php echo htmlspecialchars($ss_user_name); ?></div>
            <div class="ss-menu-email"><?php echo htmlspecialchars($ss_user_email); ?></div>
        </div>
        <button class="ss-menu-item" onclick="ssOpenAccountModal()">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg>
            <span><?php echo htmlspecialchars(t('self-service.menu.my_account')); ?></span>
        </button>
        <button class="ss-menu-item" onclick="ssOpenMfaModal()">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path></svg>
            <span><?php echo htmlspecialchars(t('self-service.menu.mfa')); ?></span>
            <span class="ss-mfa-badge disabled" id="ssMfaBadge"><?php echo htmlspecialchars(t('self-service.menu.mfa_off')); ?></span>
        </button>
        <?php if ($__hasAnalystAccount): ?>
        <?php /* GH #169: the analyst LOGIN, not "/". "/" sends anyone without an
                 analyst session to the install's front door (discussion #63), and
                 on an install whose front door is the portal that reopened the
                 portal. auth/login.php sends a signed-in analyst on to the console
                 itself, so this works signed in or not - the same as the analyst
                 side's link to self-service/. */ ?>
        <button class="ss-menu-item" onclick="window.open('<?php echo BASE_URL; ?>auth/login.php', '_blank', 'noopener');">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"></path><polyline points="15 3 21 3 21 9"></polyline><line x1="10" y1="14" x2="21" y2="3"></line></svg>
            <span><?php echo htmlspecialchars(t('self-service.menu.analyst_console')); ?></span>
        </button>
        <?php endif; ?>
        <div class="ss-menu-divider"></div>
        <button class="ss-menu-item logout-item" onclick="ssConfirmLogout()">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path><polyline points="16 17 21 12 16 7"></polyline><line x1="21" y1="12" x2="9" y2="12"></line></svg>
            <span><?php echo htmlspecialchars(t('self-service.menu.logout')); ?></span>
        </button>
    </div>
</div>

<!-- My Account Modal -->
<div class="ss-modal" id="ssAccountModal">
    <div class="ss-modal-box">
        <div class="ss-modal-header">
            <?php echo htmlspecialchars(t('self-service.account.heading')); ?>
        </div>
        <div class="ss-modal-body">
            <div id="ssAcctMsg" class="ss-msg"></div>

            <div class="ss-form-group">
                <label class="ss-form-label"><?php echo htmlspecialchars(t('self-service.account.preferred_name')); ?></label>
                <input type="text" class="ss-form-input" id="ssPreferredName" placeholder="<?php echo htmlspecialchars(t('self-service.account.preferred_name_placeholder')); ?>" autocomplete="off">
                <div class="ss-form-hint"><?php echo htmlspecialchars(t('self-service.account.preferred_name_hint')); ?></div>
            </div>

            <?php /* Your own contact details.
                     The narrowest of the three field lists — see
                     USER_SELF_EDITABLE_FIELDS in includes/users.php for why
                     department, employee ID and manager are deliberately absent.
                     Saved by the SAME button as the preferred name: one Save for
                     "things about me" reads as one action, and two adjacent Save
                     buttons invite the reader to wonder which one they need. */ ?>
            <div id="ssContactBlock">
                <div class="ss-msg" id="ssManagedNote" style="display:none;"></div>

                <div class="ss-form-group">
                    <label class="ss-form-label" for="ssJobTitle"><?php echo htmlspecialchars(t('self-service.account.job_title')); ?></label>
                    <input type="text" class="ss-form-input" id="ssJobTitle" maxlength="150" placeholder="<?php echo htmlspecialchars(t('self-service.account.job_title_placeholder')); ?>" autocomplete="off">
                </div>

                <div class="ss-form-group">
                    <label class="ss-form-label" for="ssOffice"><?php echo htmlspecialchars(t('self-service.account.office')); ?></label>
                    <input type="text" class="ss-form-input" id="ssOffice" maxlength="150" placeholder="<?php echo htmlspecialchars(t('self-service.account.office_placeholder')); ?>" autocomplete="off">
                    <div class="ss-form-hint"><?php echo htmlspecialchars(t('self-service.account.office_hint')); ?></div>
                </div>

                <div class="ss-form-group">
                    <label class="ss-form-label" for="ssPhone"><?php echo htmlspecialchars(t('self-service.account.phone')); ?></label>
                    <input type="tel" class="ss-form-input" id="ssPhone" maxlength="50" placeholder="<?php echo htmlspecialchars(t('self-service.account.phone_placeholder')); ?>" autocomplete="tel">
                </div>

                <div class="ss-form-group">
                    <label class="ss-form-label" for="ssMobile"><?php echo htmlspecialchars(t('self-service.account.mobile')); ?></label>
                    <input type="tel" class="ss-form-input" id="ssMobile" maxlength="50" placeholder="<?php echo htmlspecialchars(t('self-service.account.mobile_placeholder')); ?>" autocomplete="tel">
                    <div class="ss-form-hint"><?php echo htmlspecialchars(t('self-service.account.contact_hint')); ?></div>
                </div>
            </div>

            <div style="margin-bottom:var(--space-6, 24px);">
                <button class="ss-btn ss-btn-primary" id="ssNameSaveBtn" onclick="ssSavePreferredName()"><?php echo htmlspecialchars(t('self-service.account.save')); ?></button>
            </div>

            <?php /* GH #308: other addresses - mail from them files under this account. Each is
                     linked only once the link emailed to it is opened (confirm-address.php).
                     Hidden until the server says the feature is there. */ ?>
            <div id="ssAddrBlock" style="border-top:1px solid var(--border, #e0e0e0); padding-top:var(--space-5, 20px); margin-bottom:var(--space-6, 24px);" hidden>
                <div style="font-size:var(--font-size-xl, 16px);font-weight:600;color:var(--text,#333);margin-bottom:6px;"><?php echo htmlspecialchars(t('self-service.account.addr_title')); ?></div>
                <div class="ss-form-hint" style="margin-bottom:var(--space-3, 12px);"><?php echo htmlspecialchars(t('self-service.account.addr_intro')); ?></div>
                <div id="ssAddrMsg" class="ss-msg"></div>
                <div id="ssAddrList" style="margin-bottom:var(--space-3, 12px);"></div>
                <div style="display:flex;gap:var(--space-2, 8px);">
                    <input type="email" class="ss-form-input" id="ssAddrNew" maxlength="255" placeholder="<?php echo htmlspecialchars(t('self-service.account.addr_placeholder')); ?>" autocomplete="off" style="flex:1;">
                    <button class="ss-btn ss-btn-primary" id="ssAddrAddBtn" onclick="ssAddAddress()"><?php echo htmlspecialchars(t('self-service.account.addr_add')); ?></button>
                </div>
                <div class="ss-form-hint"><?php echo htmlspecialchars(t('self-service.account.addr_hint')); ?></div>
            </div>

            <!-- Appearance. Analysts pick a palette from the waffle menu; portal
                 users have no waffle menu, so their picker lives here. Saves and
                 applies immediately — no page reload, because the whole portal is
                 driven by theme tokens on <html data-theme>. -->
            <div style="border-top:1px solid var(--border, #e0e0e0); padding-top:var(--space-5, 20px); margin-bottom:var(--space-6, 24px);">
                <div style="font-size:var(--font-size-xl, 16px);font-weight:600;color:var(--text,#333);margin-bottom:var(--space-3, 12px);">
                    <?php echo htmlspecialchars(t('self-service.account.appearance')); ?>
                </div>
                <div class="ss-theme-picker" id="ssThemePicker">
                    <?php foreach (Theme::all() as $tid => $meta): ?>
                    <button type="button" class="ss-theme-option" data-theme-id="<?php echo htmlspecialchars($tid); ?>"
                            onclick="ssSetTheme(this.dataset.themeId)">
                        <span class="ss-theme-swatch ss-theme-swatch-<?php echo htmlspecialchars($tid); ?>"></span>
                        <?php echo htmlspecialchars(t('self-service.account.theme_' . $tid)); ?>
                    </button>
                    <?php endforeach; ?>
                </div>
                <div class="ss-form-hint"><?php echo htmlspecialchars(t('self-service.account.appearance_hint')); ?></div>
            </div>

            <!-- Language (GH #368). Portal users have no analyst preferences page,
                 so their language lives here. The page reloads after a change:
                 the labels are rendered on the server. -->
            <?php
                require_once __DIR__ . '/../../includes/functions.php';
                require_once __DIR__ . '/../../includes/portal_preferences.php';
                try {
                    $__ssLang = portalPrefGet(connectToDatabase(), (int)($_SESSION['ss_user_id'] ?? 0), PORTAL_LANGUAGE_KEY, '');
                } catch (Throwable $__e) {
                    $__ssLang = '';
                }
                if (!array_key_exists($__ssLang, I18n::getSupportedLocales())) $__ssLang = '';
            ?>
            <div style="border-top:1px solid var(--border, #e0e0e0); padding-top:var(--space-5, 20px); margin-bottom:var(--space-6, 24px);">
                <label for="ssLanguage" style="display:block;font-size:var(--font-size-xl, 16px);font-weight:600;color:var(--text,#333);margin-bottom:var(--space-3, 12px);">
                    <?php echo htmlspecialchars(t('self-service.account.language')); ?>
                </label>
                <select id="ssLanguage" class="ss-form-input" onchange="ssSetLanguage(this.value)">
                    <option value=""<?php echo $__ssLang === '' ? ' selected' : ''; ?>><?php echo htmlspecialchars(t('self-service.account.language_browser')); ?></option>
                    <?php foreach (I18n::getSupportedLocales() as $__code => $__native): ?>
                    <option value="<?php echo htmlspecialchars($__code); ?>"<?php echo $__code === $__ssLang ? ' selected' : ''; ?> lang="<?php echo htmlspecialchars($__code); ?>"><?php echo htmlspecialchars($__native); ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="ss-form-hint"><?php echo htmlspecialchars(t('self-service.account.language_hint')); ?></div>
            </div>

            <?php
                // Signs in through SSO or a directory? Then the FreeITSM password is never
                // used: grey the form out and say where to change it instead.
                require_once __DIR__ . '/../../includes/password_managed_elsewhere.php';
                try {
                    $__ssPwElsewhere = passwordManagedElsewhere(connectToDatabase(), 'user', (int)($_SESSION['ss_user_id'] ?? 0));
                } catch (Throwable $__e) {
                    $__ssPwElsewhere = null;
                }
                $__ssPwOff = $__ssPwElsewhere ? ' disabled' : '';
            ?>
            <div style="border-top:1px solid var(--border, #e0e0e0); padding-top:var(--space-5, 20px);">
                <div style="font-size:var(--font-size-xl, 16px);font-weight:600;color:var(--text,#333);margin-bottom:var(--space-4, 16px);"><?php echo htmlspecialchars(t('self-service.account.change_password')); ?></div>
                <?php if ($__ssPwElsewhere): ?>
                <div class="ss-msg info" id="ssPwElsewhere"><?php echo htmlspecialchars(t('self-service.account.pw_managed_' . $__ssPwElsewhere)); ?></div>
                <?php endif; ?>
                <div id="ssPwMsg" class="ss-msg"></div>
                <div class="ss-form-group">
                    <label class="ss-form-label"><?php echo htmlspecialchars(t('self-service.account.current_password')); ?></label>
                    <input type="password" class="ss-form-input" id="ssPwCurrent" autocomplete="current-password"<?php echo $__ssPwOff; ?>>
                </div>
                <div class="ss-form-group">
                    <label class="ss-form-label"><?php echo htmlspecialchars(t('self-service.account.new_password')); ?></label>
                    <input type="password" class="ss-form-input" id="ssPwNew" autocomplete="new-password"<?php echo $__ssPwOff; ?>>
                </div>
                <div class="ss-form-group">
                    <label class="ss-form-label"><?php echo htmlspecialchars(t('self-service.account.confirm_new_password')); ?></label>
                    <input type="password" class="ss-form-input" id="ssPwConfirm" autocomplete="new-password"<?php echo $__ssPwOff; ?>>
                </div>
                <button class="ss-btn ss-btn-primary" id="ssPwSaveBtn" onclick="ssSavePassword()"<?php echo $__ssPwOff; ?>><?php echo htmlspecialchars(t('self-service.account.change')); ?></button>
            </div>
        </div>
        <div class="ss-modal-footer">
            <button class="ss-btn ss-btn-secondary" onclick="ssCloseAccountModal()"><?php echo htmlspecialchars(t('self-service.account.close')); ?></button>
        </div>
    </div>
</div>

<!-- MFA Modal -->
<div class="ss-modal" id="ssMfaModal">
    <div class="ss-modal-box">
        <div class="ss-modal-header">
            <?php echo htmlspecialchars(t('self-service.mfa.heading')); ?>
        </div>
        <div class="ss-modal-body">
            <div id="ssMfaMsg" class="ss-msg"></div>
            <div id="ssMfaContent"><?php echo htmlspecialchars(t('self-service.mfa.loading')); ?></div>
        </div>
        <div class="ss-modal-footer">
            <button class="ss-btn ss-btn-secondary" onclick="ssCloseMfaModal()"><?php echo htmlspecialchars(t('self-service.mfa.close')); ?></button>
        </div>
    </div>
</div>

<script src="../assets/js/vendor/qrcode.js?v=2.0.4"></script>
<script src="../assets/js/vendor/qrcode_UTF8.js?v=2.0.4"></script>
<script>
const _ssApi = '../api/self-service/';
const _mfaApi = '../api/myaccount/';

// Local HTML-escape helper — self-contained so this fragment works on pages
// that don't define their own escapeHtml (e.g. the help page).
function _ssEsc(text) {
    const div = document.createElement('div');
    div.textContent = text || '';
    return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

/* --- User Menu --- */
function ssToggleMenu() {
    const menu = document.getElementById('ssUserMenu');
    const overlay = document.getElementById('ssMenuOverlay');
    if (menu.classList.contains('active')) {
        ssCloseMenu();
    } else {
        menu.classList.add('active');
        overlay.classList.add('active');
        ssLoadMfaBadge();
    }
}

function ssCloseMenu() {
    document.getElementById('ssUserMenu').classList.remove('active');
    document.getElementById('ssMenuOverlay').classList.remove('active');
}

/* --- MFA Badge --- */
let _ssMfaEnabled = false;

async function ssLoadMfaBadge() {
    try {
        const resp = await fetch(_mfaApi + 'get_mfa_status.php?ctx=user');
        const data = await resp.json();
        const badge = document.getElementById('ssMfaBadge');
        _ssMfaEnabled = data.success && data.mfa_enabled;
        if (_ssMfaEnabled) {
            badge.className = 'ss-mfa-badge enabled';
            badge.textContent = window.t('self-service.menu.mfa_on');
        } else {
            badge.className = 'ss-mfa-badge disabled';
            badge.textContent = window.t('self-service.menu.mfa_off');
        }
    } catch (e) {}
}

/* --- Account Modal --- */
function ssOpenAccountModal() {
    ssCloseMenu();
    document.getElementById('ssAcctMsg').className = 'ss-msg';
    document.getElementById('ssPwMsg').className = 'ss-msg';
    document.getElementById('ssPwCurrent').value = '';
    document.getElementById('ssPwNew').value = '';
    document.getElementById('ssPwConfirm').value = '';
    document.getElementById('ssAccountModal').classList.add('active');
    ssLoadProfile();
    ssLoadAddresses();
}

/* ---- GH #308: other email addresses -------------------------------------------------- */
function ssAddrEsc(s) { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;'); }
function ssAddrMsg(text, kind) { const m = document.getElementById('ssAddrMsg'); m.textContent = text || ''; m.className = 'ss-msg' + (text ? ' ' + (kind || 'success') : ''); }
/** The person's main address, linked ones (with Remove) and ones waiting for their confirmation link. */
async function ssLoadAddresses() {
    const block = document.getElementById('ssAddrBlock');
    try {
        const data = await (await fetch(_ssApi + 'addresses.php')).json();
        if (!data.success || !data.ready) { block.hidden = true; return; }
        block.hidden = false;
        const row = (email, note, removable) => '<div style="display:flex;align-items:center;gap:10px;padding:6px 0;border-bottom:1px solid var(--border-soft, #eee);">'
            + '<span style="flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;">' + ssAddrEsc(email) + '</span>'
            + '<span class="ss-form-hint" style="margin:0;">' + ssAddrEsc(note) + '</span>'
            + (removable ? '<button class="ss-btn ss-btn-secondary" style="padding:var(--space-1, 4px) 10px;" data-addr="' + ssAddrEsc(email) + '" onclick="ssRemoveAddress(this.dataset.addr)">' + ssAddrEsc(window.t('self-service.account.addr_remove')) + '</button>' : '')
            + '</div>';
        document.getElementById('ssAddrList').innerHTML =
            (data.main ? row(data.main, window.t('self-service.account.addr_main'), false) : '')
            + (data.linked || []).map(a => row(a.email, window.t('self-service.account.addr_linked'), true)).join('')
            + (data.pending || []).map(a => row(a.email, window.t('self-service.account.addr_pending'), true)).join('');
    } catch (e) { block.hidden = true; }
}
/** Adds an address: a confirmation link is emailed to it, and it is linked when that is opened. */
async function ssAddAddress() {
    const input = document.getElementById('ssAddrNew'), btn = document.getElementById('ssAddrAddBtn');
    const email = input.value.trim();
    if (!email) return;
    btn.disabled = true;
    try {
        const data = await (await fetch(_ssApi + 'addresses.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'add', email }) })).json();
        if (data.success) { input.value = ''; ssAddrMsg(window.t('self-service.account.addr_sent', { email })); }
        else ssAddrMsg(window.t('self-service.account.' + (data.error || 'addr_err_failed')), 'error');
    } catch (e) { ssAddrMsg(window.t('self-service.account.addr_err_failed'), 'error'); }
    btn.disabled = false;
    ssLoadAddresses();
}
/** Removes a linked address (or cancels one waiting). Tickets already raised from it stay where they are. */
async function ssRemoveAddress(email) {
    try {
        await fetch(_ssApi + 'addresses.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'remove', email }) });
        ssAddrMsg(window.t('self-service.account.addr_removed'));
    } catch (e) { ssAddrMsg(window.t('self-service.account.addr_err_failed'), 'error'); }
    ssLoadAddresses();
}

function ssCloseAccountModal() {
    document.getElementById('ssAccountModal').classList.remove('active');
}

/* Payload key -> field id for "your own contact details". The server sends the
   authoritative list in `data.fields`; this only says where each one is drawn. */
const SS_CONTACT_ELS = {
    job_title: 'ssJobTitle',
    office:    'ssOffice',
    phone:     'ssPhone',
    mobile:    'ssMobile',
};

/* Which contact fields this person may change: offered by the administrator
   (System → Portal profile) and not owned by a directory. Set from the server on
   every load, never assumed. ⚠️ It starts EMPTY: an unloaded list must not read
   as "editable", because the user would then type into a form whose Save is
   going to be refused — or worse, on a future code path, accepted. Pessimistic
   until the server says otherwise. */
let ssEditableFields = [];

async function ssLoadProfile() {
    const note = document.getElementById('ssManagedNote');
    try {
        const resp = await fetch(_ssApi + 'get_profile.php');
        const data = await resp.json();

        // ⚠️ A failed load must NOT leave an empty, editable, saveable form.
        // Every field would read as "blank" and Save would write those blanks
        // over real values the user never saw. Lock it and say so instead.
        if (!data.success) {
            ssEditableFields = [];
            ssSetContactEnabled([]);
            note.style.display = '';
            note.className = 'ss-msg error';
            note.textContent = window.t('self-service.account.load_failed');
            return;
        }

        document.getElementById('ssPreferredName').value = data.preferred_name || '';

        // Drive the form from the server's list: a field the administrator has
        // switched off (System → Portal profile) is not shown at all, and is
        // never posted.
        const offered = Array.isArray(data.fields) ? data.fields : [];
        const locked  = Array.isArray(data.locked) ? data.locked : [];
        Object.entries(SS_CONTACT_ELS).forEach(function ([key, id]) {
            const el = document.getElementById(id);
            if (!el) return;
            const group = el.closest('.ss-form-group');
            if (group) group.style.display = offered.includes(key) ? '' : 'none';
            el.value = offered.includes(key) ? (data[key] || '') : '';
        });
        document.getElementById('ssContactBlock').style.display = offered.length ? '' : 'none';

        ssEditableFields = offered.filter(function (k) { return !locked.includes(k); });
        ssSetContactEnabled(ssEditableFields);
        if (locked.length) {
            // ⚠️ `.ss-msg info`, not `.ss-msg`. The base class is display:none.
            note.className = 'ss-msg info';
            note.style.display = '';
            note.textContent = window.t('self-service.account.managed_note');
        } else if (data.address_book) {
            // Somebody else's system is being written to - say so before they save.
            note.className = 'ss-msg info';
            note.style.display = '';
            note.textContent = window.t('self-service.account.address_book_note');
        } else {
            note.style.display = 'none';
        }
    } catch (e) {
        ssEditableFields = [];
        ssSetContactEnabled([]);
        note.style.display = '';
        note.className = 'ss-msg error';
        note.textContent = window.t('self-service.account.load_failed');
    }
}

/* `disabled` rather than `readonly`: read-only still looks typeable and still
   submits, and the point is that these values are the directory's to change. */
function ssSetContactEnabled(editable) {
    Object.entries(SS_CONTACT_ELS).forEach(function ([key, id]) {
        const el = document.getElementById(id);
        if (el) el.disabled = !editable.includes(key);
    });
}

function ssShowAcctMsg(msg, type) {
    const el = document.getElementById('ssAcctMsg');
    el.className = 'ss-msg ' + type;
    el.textContent = msg;
}

/**
 * Switch colour palette. Applies instantly by swapping the attributes on <html>
 * — the whole portal is driven by theme tokens, so nothing needs reloading —
 * then persists to the user record so it sticks on the next visit.
 */
async function ssSetTheme(themeId) {
    const modes = { 'default': 'light', 'dark': 'dark' };
    document.documentElement.setAttribute('data-theme', themeId);
    document.documentElement.setAttribute('data-theme-mode', modes[themeId] || 'light');
    ssMarkSelectedTheme(themeId);

    try {
        await fetch('../api/self-service/save_theme.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ theme: themeId })
        });
    } catch (e) {
        // The visual change already happened; a failed save just means it won't
        // persist. Not worth an error banner over.
        console.warn('Could not save theme preference', e);
    }
}

/**
 * Save the portal user's language (GH #368) and reload, since every label is
 * rendered on the server. '' goes back to the browser's language.
 */
async function ssSetLanguage(code) {
    const sel = document.getElementById('ssLanguage');
    if (sel) sel.disabled = true;
    try {
        const r = await fetch('../api/self-service/preference.php', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ key: 'interface_language', value: code })
        });
        const d = await r.json();
        if (d.success && d.stored !== false) { window.location.reload(); return; }
        ssShowAcctMsg((d && d.error) || (window.t ? window.t('self-service.account.language_failed') : 'Could not save your language.'), 'error');
    } catch (e) {
        ssShowAcctMsg(window.t ? window.t('self-service.account.language_failed') : 'Could not save your language.', 'error');
    }
    if (sel) sel.disabled = false;
}

function ssMarkSelectedTheme(themeId) {
    document.querySelectorAll('.ss-theme-option').forEach(function (btn) {
        btn.classList.toggle('selected', btn.dataset.themeId === themeId);
    });
}

document.addEventListener('DOMContentLoaded', function () {
    ssMarkSelectedTheme(document.documentElement.getAttribute('data-theme') || 'default');
});

async function ssSavePreferredName() {
    const btn = document.getElementById('ssNameSaveBtn');
    btn.disabled = true;
    document.getElementById('ssAcctMsg').className = 'ss-msg';

    const payload = { preferred_name: document.getElementById('ssPreferredName').value.trim() };

    // ⚠️ Only the fields this person may change are posted. update_profile.php
    // refuses the whole save if a body mentions a locked or switched-off one,
    // so posting them would turn "I changed my preferred name" into an error
    // about a job title — the preferred name must stay editable for everybody.
    ssEditableFields.forEach(function (key) {
        const el = document.getElementById(SS_CONTACT_ELS[key]);
        if (el) payload[key] = el.value.trim();
    });

    try {
        const resp = await fetch(_ssApi + 'update_profile.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
        const data = await resp.json();
        if (data.success) {
            ssShowAcctMsg(window.t('self-service.account.details_saved'), 'success');
        } else if (data.error === 'managed') {
            // The record became directory-owned since the form was opened.
            // Re-read rather than arguing with a stale page.
            ssShowAcctMsg(window.t('self-service.account.managed_note'), 'error');
            ssLoadProfile();
        } else if (data.error === 'not_offered') {
            ssShowAcctMsg(window.t('self-service.account.not_offered'), 'error');
            ssLoadProfile();
        } else if (data.error === 'address_book') {
            // Nothing was saved, here or there - see update_profile.php.
            ssShowAcctMsg(window.t(data.conflict
                ? 'self-service.account.address_book_conflict'
                : 'self-service.account.address_book_failed'), 'error');
        } else if (data.error === 'too_long') {
            ssShowAcctMsg(window.t('self-service.account.too_long', { max: data.max }), 'error');
        } else {
            ssShowAcctMsg(data.error, 'error');
        }
    } catch (e) {
        ssShowAcctMsg(window.t('self-service.account.name_save_failed'), 'error');
    }
    btn.disabled = false;
}

async function ssSavePassword() {
    const btn = document.getElementById('ssPwSaveBtn');
    const msgEl = document.getElementById('ssPwMsg');
    msgEl.className = 'ss-msg';
    btn.disabled = true;

    const current = document.getElementById('ssPwCurrent').value;
    const newPw = document.getElementById('ssPwNew').value;
    const confirm = document.getElementById('ssPwConfirm').value;

    if (!current || !newPw || !confirm) {
        msgEl.className = 'ss-msg error';
        msgEl.textContent = window.t('self-service.account.pw_fields_required');
        btn.disabled = false;
        return;
    }

    try {
        const resp = await fetch(_ssApi + 'change_password.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ current_password: current, new_password: newPw, confirm_password: confirm })
        });
        const data = await resp.json();
        if (data.success) {
            msgEl.className = 'ss-msg success';
            msgEl.textContent = window.t('self-service.account.pw_changed');
            document.getElementById('ssPwCurrent').value = '';
            document.getElementById('ssPwNew').value = '';
            document.getElementById('ssPwConfirm').value = '';
        } else {
            msgEl.className = 'ss-msg error';
            msgEl.textContent = data.error;
        }
    } catch (e) {
        msgEl.className = 'ss-msg error';
        msgEl.textContent = window.t('self-service.account.pw_change_failed');
    }
    btn.disabled = false;
}

/* --- MFA Modal --- */
function ssOpenMfaModal() {
    ssCloseMenu();
    document.getElementById('ssMfaMsg').className = 'ss-msg';
    document.getElementById('ssMfaContent').innerHTML = _ssEsc(window.t('self-service.mfa.loading'));
    document.getElementById('ssMfaModal').classList.add('active');
    ssLoadMfaContent();
}

function ssCloseMfaModal() {
    document.getElementById('ssMfaModal').classList.remove('active');
}

function ssShowMfaMsg(msg, type) {
    const el = document.getElementById('ssMfaMsg');
    el.className = 'ss-msg ' + type;
    el.textContent = msg;
}

async function ssLoadMfaContent() {
    try {
        const resp = await fetch(_mfaApi + 'get_mfa_status.php?ctx=user');
        const data = await resp.json();
        _ssMfaEnabled = data.success && data.mfa_enabled;
        ssRenderMfaContent();
    } catch (e) {
        document.getElementById('ssMfaContent').innerHTML = '<p>' + _ssEsc(window.t('self-service.mfa.load_failed')) + '</p>';
    }
}

function ssRenderMfaContent() {
    const container = document.getElementById('ssMfaContent');
    if (_ssMfaEnabled) {
        container.innerHTML =
            '<div class="ss-mfa-status-card enabled">' +
                '<div class="ss-mfa-status-title" style="color:var(--success-text,#2e7d32);">' + _ssEsc(window.t('self-service.mfa.enabled_title')) + '</div>' +
                '<div class="ss-mfa-status-desc">' + _ssEsc(window.t('self-service.mfa.enabled_desc')) + '</div>' +
            '</div>' +
            '<div>' +
                '<p style="font-size:var(--font-size-md, 13px);color:var(--text-muted,#666);margin:0 0 var(--space-3, 12px) 0;">' + _ssEsc(window.t('self-service.mfa.disable_prompt')) + '</p>' +
                '<div class="ss-form-group">' +
                    '<input type="password" class="ss-form-input" id="ssMfaDisablePw" placeholder="' + _ssEsc(window.t('self-service.mfa.disable_placeholder')) + '">' +
                '</div>' +
                '<button class="ss-btn ss-btn-danger" onclick="ssDisableMfa()">' + _ssEsc(window.t('self-service.mfa.disable')) + '</button>' +
            '</div>';
    } else {
        container.innerHTML =
            '<div class="ss-mfa-status-card not-enabled">' +
                '<div class="ss-mfa-status-title">' + _ssEsc(window.t('self-service.mfa.not_enabled_title')) + '</div>' +
                '<div class="ss-mfa-status-desc">' + _ssEsc(window.t('self-service.mfa.not_enabled_desc')) + '</div>' +
            '</div>' +
            '<button class="ss-btn ss-btn-primary" onclick="ssStartMfaSetup()">' + _ssEsc(window.t('self-service.mfa.setup')) + '</button>';
    }
}

async function ssStartMfaSetup() {
    const container = document.getElementById('ssMfaContent');
    container.innerHTML = '<p style="color:var(--text-dim,#888);">' + _ssEsc(window.t('self-service.mfa.generating')) + '</p>';

    try {
        const resp = await fetch(_mfaApi + 'setup_mfa.php?ctx=user', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({})
        });
        const data = await resp.json();
        if (!data.success) {
            ssShowMfaMsg(data.error, 'error');
            ssRenderMfaContent();
            return;
        }

        let qrHtml = '';
        try {
            const qr = qrcode(0, 'M');
            qr.addData(data.uri);
            qr.make();
            qrHtml = qr.createImgTag(5, 0);
        } catch (e) {
            qrHtml = '<p style="color:var(--danger-text,#c62828);">' + _ssEsc(window.t('self-service.mfa.qr_failed')) + '</p>';
        }

        container.innerHTML =
            '<p style="font-size:var(--font-size-md, 13px);color:var(--text,#333);margin:0 0 var(--space-4, 16px) 0;">' + window.t('self-service.mfa.step1') + '</p>' +
            '<div class="ss-qr-container">' + qrHtml + '</div>' +
            '<div class="ss-secret-display">' +
                '<code>' + _ssEsc(data.secret) + '</code>' +
                '<p>' + _ssEsc(window.t('self-service.mfa.manual_key')) + '</p>' +
            '</div>' +
            '<p style="font-size:var(--font-size-md, 13px);color:var(--text,#333);margin:0 0 var(--space-3, 12px) 0;">' + window.t('self-service.mfa.step2') + '</p>' +
            '<div class="ss-verify-row">' +
                '<div class="ss-form-group">' +
                    '<input type="text" class="ss-form-input ss-otp-input" id="ssMfaVerifyCode" maxlength="6" placeholder="000000" inputmode="numeric" autocomplete="one-time-code">' +
                '</div>' +
                '<button class="ss-btn ss-btn-primary" id="ssMfaVerifyBtn" onclick="ssVerifyMfaSetup()" style="margin-bottom:0;height:40px;">' + _ssEsc(window.t('self-service.mfa.verify')) + '</button>' +
            '</div>';
        setTimeout(() => document.getElementById('ssMfaVerifyCode').focus(), 100);
    } catch (e) {
        ssShowMfaMsg(window.t('self-service.mfa.setup_failed'), 'error');
        ssRenderMfaContent();
    }
}

async function ssVerifyMfaSetup() {
    const code = document.getElementById('ssMfaVerifyCode').value.trim();
    if (!code || code.length !== 6) {
        ssShowMfaMsg(window.t('self-service.mfa.enter_6_digit'), 'error');
        return;
    }

    const btn = document.getElementById('ssMfaVerifyBtn');
    btn.disabled = true;

    try {
        const resp = await fetch(_mfaApi + 'verify_mfa.php?ctx=user', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ code: code })
        });
        const data = await resp.json();
        if (data.success) {
            ssShowMfaMsg(window.t('self-service.mfa.enabled_success'), 'success');
            _ssMfaEnabled = true;
            ssLoadMfaBadge();
            setTimeout(() => {
                document.getElementById('ssMfaMsg').className = 'ss-msg';
                ssRenderMfaContent();
            }, 2000);
        } else {
            ssShowMfaMsg(data.error, 'error');
            btn.disabled = false;
        }
    } catch (e) {
        ssShowMfaMsg(window.t('self-service.mfa.verify_failed'), 'error');
        btn.disabled = false;
    }
}

async function ssDisableMfa() {
    const pw = document.getElementById('ssMfaDisablePw').value;
    if (!pw) {
        ssShowMfaMsg(window.t('self-service.mfa.password_required'), 'error');
        return;
    }

    try {
        const resp = await fetch(_mfaApi + 'disable_mfa.php?ctx=user', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ password: pw })
        });
        const data = await resp.json();
        if (data.success) {
            ssShowMfaMsg(window.t('self-service.mfa.disabled_success'), 'success');
            _ssMfaEnabled = false;
            ssLoadMfaBadge();
            setTimeout(() => {
                document.getElementById('ssMfaMsg').className = 'ss-msg';
                ssRenderMfaContent();
            }, 2000);
        } else {
            ssShowMfaMsg(data.error, 'error');
        }
    } catch (e) {
        ssShowMfaMsg(window.t('self-service.mfa.disable_failed'), 'error');
    }
}

/* --- Keyboard & click handlers --- */
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        ssCloseMenu();
        ssCloseAccountModal();
        ssCloseMfaModal();
    }
});

/* Sign out, after the same confirm dialog the rest of FreeITSM uses. Falls
   back to the browser's own only if confirm.js failed to load, so the button
   can never become one that does nothing. */
async function ssConfirmLogout() {
    ssCloseMenu();
    let ok;
    if (typeof window.showConfirm === 'function') {
        ok = await window.showConfirm({
            title:       window.t('self-service.menu.logout'),
            message:     window.t('self-service.menu.logout_confirm'),
            okLabel:     window.t('self-service.menu.logout'),
            cancelLabel: window.t('common.cancel'),
            okClass:     'primary'
        });
    } else {
        ok = confirm(window.t('self-service.menu.logout_confirm'));
    }
    if (ok) window.location.href = 'logout.php';
}

/* Close on a click on the backdrop - but only a click that STARTED there.
   🔴 A browser reports mousedown-inside + mouseup-outside as a `click` on the
   nearest common ancestor, which is the backdrop. So selecting text in a field
   and letting go past the edge of the dialog used to close it, and lose
   whatever was being typed. Same idiom as the contracts screens. */
function ssBackdropClose(modalId, close) {
    const modal = document.getElementById(modalId);
    let downOnBackdrop = false;
    modal.addEventListener('mousedown', function (e) { downOnBackdrop = e.target === modal; });
    modal.addEventListener('click', function (e) {
        if (e.target === modal && downOnBackdrop) close();
        downOnBackdrop = false;
    });
}
ssBackdropClose('ssAccountModal', ssCloseAccountModal);
ssBackdropClose('ssMfaModal', ssCloseMfaModal);
</script>
