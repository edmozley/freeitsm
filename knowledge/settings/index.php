<?php
/**
 * Knowledge Settings - Configure outbound email settings
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/ai_settings_panel.php';
require_once '../../includes/theme.php';
require_once '../../includes/timezone.php';
I18n::initFromSession();
Tz::init();

// Check if user is logged in
if (!isset($_SESSION['analyst_id'])) {
    header('Location: ../../auth/login.php');
    exit;
}
require_once '../../includes/settings_manifest.php';
requireModuleAccess('knowledge');

// RBAC Layer 2: only the tabs this analyst may see are rendered.
$settingsManifest = settingsManifestFor('knowledge');
$visibleTabs      = settingsVisibleTabs(connectToDatabase(), (int) $_SESSION['analyst_id'], $settingsManifest);
$activeTabId      = settingsFirstTabId($visibleTabs);

$analyst_name = $_SESSION['analyst_name'] ?? 'Analyst';
$current_page = 'settings';
$path_prefix = '../../';  // Two levels up from knowledge/settings/
$translationNamespaces = ['common', 'knowledge'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('knowledge', t('knowledge.nav.settings'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../../assets/css/knowledge-classifications.css?v=2">   <!-- GH #640 -->
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <script src="../../assets/js/ai-settings.js?v=6"></script>
    <style>
        /* Page-specific overrides for settings page */
        .container {
            height: calc(100vh - 48px);
            overflow-y: auto;
            max-width: none;
            margin: 0;
            padding: var(--space-4, 16px) 30px var(--space-6, 24px);
        }

        .form-group {
            margin-bottom: var(--space-5, 20px);
        }

        .form-group label {
            display: block;
            font-weight: 500;
            margin-bottom: 6px;
            color: var(--text, #333);
        }

        /* Text-style inputs only — scoping by :not(...) so radios / checkboxes
           on this page (e.g. the Left panel tab) aren't stretched to 100%. */
        .form-group input:not([type="radio"]):not([type="checkbox"]),
        .form-group select {
            width: 100%;
            padding: 10px var(--space-3, 12px);
            border: 1px solid var(--border, #ddd);
            border-radius: var(--radius-sm, 4px);
            font-size: var(--font-size-lg, 14px);
        }

        .form-group input:not([type="radio"]):not([type="checkbox"]):focus,
        .form-group select:focus {
            outline: none;
            border-color: var(--kb-accent, #8764b8);
            box-shadow: 0 0 0 2px rgba(135, 100, 184, 0.1);
        }

        .form-group small {
            display: block;
            margin-top: var(--space-1, 4px);
            color: var(--text-dim, #888);
            font-size: var(--font-size-sm, 12px);
        }

        /* Embeddings tab (GH #449) */
        .emb-fields { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 0 var(--space-5, 20px); }
        .emb-model-row { display: flex; gap: var(--space-2, 8px); }
        .emb-model-row select { flex: 1; min-width: 0; }
        .emb-note { padding: var(--space-3, 12px) 14px; border-radius: var(--radius-md, 6px); background: var(--surface-2, #f9f9f9); color: var(--text-muted, #666); font-size: var(--font-size-md, 13px); margin: 0 0 var(--space-4, 16px); }
        .emb-note.warn { background: var(--warning-bg, #fff3cd); color: var(--warning-text, #856404); }
        .emb-msg { font-size: var(--font-size-md, 13px); margin-left: 10px; }
        .emb-msg.ok { color: var(--success-text, #155724); }
        .emb-msg.bad { color: var(--danger-text, #721c24); }
        .emb-errors { margin: var(--space-2, 8px) 0 0; padding-left: 18px; }
        #generateEmbeddingsBtn:disabled { opacity: .5; cursor: not-allowed; }

        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: var(--space-5, 20px);
        }

        .radio-group {
            display: flex;
            flex-direction: column;
            gap: 10px;
        }

        .radio-option {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 15px;
            border: 1px solid var(--border, #ddd);
            border-radius: var(--radius-md, 6px);
            cursor: pointer;
            transition: all 0.2s;
        }

        .radio-option:hover {
            background: var(--surface-2, #f9f9f9);
        }

        .radio-option.selected {
            border-color: var(--kb-accent, #8764b8);
            background: var(--kb-accent-soft, #f8f5fb);
        }

        .radio-option input[type="radio"] {
            margin-top: 3px;
        }

        .radio-option-content {
            flex: 1;
        }

        .radio-option-title {
            font-weight: 500;
            color: var(--text, #333);
            margin-bottom: var(--space-1, 4px);
        }

        .radio-option-desc {
            font-size: var(--font-size-md, 13px);
            color: var(--text-muted, #666);
        }

        .smtp-settings {
            margin-top: var(--space-5, 20px);
            padding-top: var(--space-5, 20px);
            border-top: 1px solid var(--border, #e0e0e0);
            display: none;
        }

        .smtp-settings.active {
            display: block;
        }

        .mailbox-settings {
            margin-top: var(--space-5, 20px);
            padding-top: var(--space-5, 20px);
            border-top: 1px solid var(--border, #e0e0e0);
            display: none;
        }

        .mailbox-settings.active {
            display: block;
        }

        .form-actions {
            display: flex;
            gap: var(--space-3, 12px);
            margin-top: 30px;
            padding-top: var(--space-5, 20px);
            border-top: 1px solid var(--border, #e0e0e0);
        }

        .btn {
            padding: 10px var(--space-5, 20px);
            border-radius: var(--radius-sm, 4px);
            font-size: var(--font-size-lg, 14px);
            cursor: pointer;
            border: none;
            transition: all 0.2s;
        }

        .btn-primary {
            background: var(--kb-accent, #8764b8);
            color: var(--kb-on-accent, white);
        }

        .btn-primary:hover {
            background: var(--kb-accent-hover, #6b4fa2);
        }

        .btn-secondary {
            background: var(--surface-hover, #f0f0f0);
            color: var(--text, #333);
            border: 1px solid var(--border, #ddd);
        }

        .btn-secondary:hover {
            background: var(--border, #e0e0e0);
        }

        .btn-test {
            background: #107c10;
            color: white;
        }

        .btn-test:hover {
            background: #0b5c0b;
        }

        .save-message {
            color: var(--success-text, #155724);
            margin-left: 15px;
            display: none;
        }

        .save-message.error {
            color: var(--danger-accent, #d13438);
        }

        .test-result {
            margin-top: 15px;
            padding: 15px;
            border-radius: var(--radius-md, 6px);
            display: none;
        }

        .test-result.success {
            display: block;
            background: var(--success-bg, #d4edda);
            border: 1px solid var(--success-bg, #c3e6cb);
            color: var(--success-text, #155724);
        }

        .test-result.error {
            display: block;
            background: var(--danger-bg, #f8d7da);
            border: 1px solid var(--danger-bg, #f5c6cb);
            color: var(--danger-text, #721c24);
        }

        /* The blast-radius note on the folder-permission setting. Lives here
           rather than in knowledge.css because this page does not link that
           file — a rule written there would simply never have applied, which is
           invisible rather than broken. Neutral by default; coloured only when
           the change would WIDEN access, since that is the direction that
           discloses rather than merely inconveniences. */
        .kb-perm-preview {
            margin: 14px 0;
            padding: 10px 14px;
            border-radius: var(--radius-md, 6px);
            border: 1px solid var(--border, #ddd);
            background: var(--surface, #fff);
            font-size: var(--font-size-md, 13px);
            color: var(--text, #333);
        }
        /* GH #640: the classifications tab */
        .kb-class-table { width: 100%; max-width: 760px; border-collapse: collapse; font-size: var(--font-size-md, 13px); background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-md, 6px); }
        .kb-class-table th { text-align: left; padding: var(--space-2, 8px) var(--space-3, 12px); background: var(--surface-2); border-bottom: 1px solid var(--border); font-weight: 600; }
        .kb-class-table td { padding: var(--space-2, 8px) var(--space-3, 12px); border-bottom: 1px solid var(--border-soft); vertical-align: middle; }
        .kb-class-table td:last-child { text-align: right; white-space: nowrap; }
        .kb-class-table .kb-class-empty { color: var(--text-muted); text-align: left; }
        .kb-class-switch { display: flex; align-items: center; gap: var(--space-2, 8px); font-weight: 600; }
        .kb-class-hint { display: block; color: var(--text-muted); margin-top: var(--space-1, 4px); }
        .kb-class-note { color: var(--warning-text); background: var(--warning-bg); padding: var(--space-2, 8px) var(--space-3, 12px); border-radius: var(--radius-md, 6px); }
        .kb-class-icon { background: none; border: none; cursor: pointer; color: var(--text-muted); padding: var(--space-1, 4px) var(--space-2, 8px); font-size: var(--font-size-md, 13px); }
        .kb-class-icon:hover { color: var(--text); }
        .kb-class-icon:disabled { opacity: .35; cursor: default; }
        .kb-perm-preview.is-widening {
            /* --danger-* , never a bare --danger: that token does not exist, and
               a phantom just inherits and looks plausible in one theme. */
            border-color: var(--danger-border, #f5c6cb);
            background: var(--danger-bg, #f8d7da);
            color: var(--danger-text, #721c24);
        }
    </style>
    <!-- Mobile: LAYER 15e handles a settings page built on .container + renderSettingsTabBar, which is this one - hence the marker on <body>. -->
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=217">
</head>
<body data-mobile-page="settings">
    <?php include '../includes/header.php'; ?>

    <div class="container">
        <?php renderSettingsTabBar($visibleTabs, $activeTabId); ?>

        <!-- Email Tab -->
        <?php if (settingsTabVisible($visibleTabs, 'email')): ?>
        <div class="tab-content<?php echo $activeTabId === 'email' ? ' active' : ''; ?>" id="email-tab" data-capability="<?php echo capKey(Cap::KNOWLEDGE_EMAIL); ?>">
            <div class="section-header">
                <h2><?php echo htmlspecialchars(t('knowledge.settings.email_heading')); ?></h2>
            </div>
            <p style="color: var(--text-muted, #666); margin-bottom: var(--space-5, 20px);"><?php echo htmlspecialchars(t('knowledge.settings.email_intro')); ?></p>

            <form id="emailSettingsForm">
                <div class="radio-group">
                    <label class="radio-option" id="optionSmtp">
                        <input type="radio" name="email_method" value="smtp" onchange="toggleEmailMethod('smtp')">
                        <div class="radio-option-content">
                            <div class="radio-option-title"><?php echo htmlspecialchars(t('knowledge.settings.method_smtp_title')); ?></div>
                            <div class="radio-option-desc"><?php echo htmlspecialchars(t('knowledge.settings.method_smtp_desc')); ?></div>
                        </div>
                    </label>

                    <label class="radio-option" id="optionMailbox">
                        <input type="radio" name="email_method" value="mailbox" onchange="toggleEmailMethod('mailbox')">
                        <div class="radio-option-content">
                            <div class="radio-option-title"><?php echo htmlspecialchars(t('knowledge.settings.method_mailbox_title')); ?></div>
                            <div class="radio-option-desc"><?php echo htmlspecialchars(t('knowledge.settings.method_mailbox_desc')); ?></div>
                        </div>
                    </label>

                    <label class="radio-option" id="optionDisabled">
                        <input type="radio" name="email_method" value="disabled" onchange="toggleEmailMethod('disabled')">
                        <div class="radio-option-content">
                            <div class="radio-option-title"><?php echo htmlspecialchars(t('knowledge.settings.method_disabled_title')); ?></div>
                            <div class="radio-option-desc"><?php echo htmlspecialchars(t('knowledge.settings.method_disabled_desc')); ?></div>
                        </div>
                    </label>
                </div>

                <!-- SMTP Settings -->
                <div class="smtp-settings" id="smtpSettings">
                    <h3 style="font-size: var(--font-size-xl, 16px); margin-bottom: 15px;"><?php echo htmlspecialchars(t('knowledge.settings.smtp_config')); ?></h3>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="smtpHost"><?php echo htmlspecialchars(t('knowledge.settings.smtp_host')); ?></label>
                            <input type="text" id="smtpHost" placeholder="<?php echo htmlspecialchars(t('knowledge.settings.smtp_host_placeholder')); ?>">
                        </div>
                        <div class="form-group">
                            <label for="smtpPort"><?php echo htmlspecialchars(t('knowledge.settings.smtp_port')); ?></label>
                            <input type="number" id="smtpPort" placeholder="<?php echo htmlspecialchars(t('knowledge.settings.smtp_port_placeholder')); ?>">
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="smtpEncryption"><?php echo htmlspecialchars(t('knowledge.settings.smtp_encryption')); ?></label>
                            <select id="smtpEncryption">
                                <option value="none"><?php echo htmlspecialchars(t('knowledge.settings.enc_none')); ?></option>
                                <option value="tls" selected><?php echo htmlspecialchars(t('knowledge.settings.enc_tls')); ?></option>
                                <option value="ssl"><?php echo htmlspecialchars(t('knowledge.settings.enc_ssl')); ?></option>
                            </select>
                            <small><?php echo htmlspecialchars(t('knowledge.settings.smtp_enc_help')); ?></small>
                        </div>
                        <div class="form-group">
                            <label for="smtpAuth"><?php echo htmlspecialchars(t('knowledge.settings.smtp_auth')); ?></label>
                            <select id="smtpAuth" onchange="toggleSmtpAuth()">
                                <option value="yes" selected><?php echo htmlspecialchars(t('knowledge.settings.auth_yes')); ?></option>
                                <option value="no"><?php echo htmlspecialchars(t('knowledge.settings.auth_no')); ?></option>
                            </select>
                        </div>
                    </div>

                    <div id="smtpAuthFields">
                        <div class="form-row">
                            <div class="form-group">
                                <label for="smtpUsername"><?php echo htmlspecialchars(t('knowledge.settings.smtp_username')); ?></label>
                                <input type="text" id="smtpUsername" placeholder="<?php echo htmlspecialchars(t('knowledge.settings.smtp_username_placeholder')); ?>">
                            </div>
                            <div class="form-group">
                                <label for="smtpPassword"><?php echo htmlspecialchars(t('knowledge.settings.smtp_password')); ?></label>
                                <input type="password" id="smtpPassword" placeholder="<?php echo htmlspecialchars(t('knowledge.settings.smtp_password_placeholder')); ?>">
                            </div>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="smtpFromEmail"><?php echo htmlspecialchars(t('knowledge.settings.smtp_from_email')); ?></label>
                        <input type="email" id="smtpFromEmail" placeholder="<?php echo htmlspecialchars(t('knowledge.settings.smtp_from_email_placeholder')); ?>">
                        <small><?php echo htmlspecialchars(t('knowledge.settings.smtp_from_email_help')); ?></small>
                    </div>

                    <div class="form-group">
                        <label for="smtpFromName"><?php echo htmlspecialchars(t('knowledge.settings.smtp_from_name')); ?></label>
                        <input type="text" id="smtpFromName" placeholder="<?php echo htmlspecialchars(t('knowledge.settings.smtp_from_name_placeholder')); ?>">
                        <small><?php echo htmlspecialchars(t('knowledge.settings.smtp_from_name_help')); ?></small>
                    </div>

                    <button type="button" class="btn btn-test" onclick="testSmtp()"><?php echo htmlspecialchars(t('knowledge.settings.test')); ?></button>
                    <div class="test-result" id="smtpTestResult"></div>
                </div>

                <!-- Mailbox Settings -->
                <div class="mailbox-settings" id="mailboxSettings">
                    <h3 style="font-size: var(--font-size-xl, 16px); margin-bottom: 15px;"><?php echo htmlspecialchars(t('knowledge.settings.mailbox_heading')); ?></h3>

                    <div class="form-group">
                        <label for="selectedMailbox"><?php echo htmlspecialchars(t('knowledge.settings.mailbox_select')); ?></label>
                        <select id="selectedMailbox">
                            <option value=""><?php echo htmlspecialchars(t('knowledge.settings.mailbox_loading')); ?></option>
                        </select>
                        <small><?php echo htmlspecialchars(t('knowledge.settings.mailbox_help')); ?></small>
                    </div>
                </div>

                <div class="form-actions">
                    <button type="submit" class="btn btn-primary"><?php echo htmlspecialchars(t('knowledge.settings.save')); ?></button>
                </div>
            </form>
        </div>

        <!-- AI Assistant Tab -->
        <?php endif; ?>

        <?php if (settingsTabVisible($visibleTabs, 'ai')): ?>
        <div class="tab-content<?php echo $activeTabId === 'ai' ? ' active' : ''; ?>" id="ai-tab" data-capability="<?php echo capKey(Cap::KNOWLEDGE_AI); ?>">
            <div class="section-header">
                <h2><?php echo htmlspecialchars(t('knowledge.settings.ai_heading')); ?></h2>
            </div>
            <p style="color: var(--text-muted, #666); margin-bottom: var(--space-5, 20px);"><?php echo htmlspecialchars(t('knowledge.settings.ai_intro')); ?></p>

            <!-- Assistant provider/model/key — reusable block (Anthropic / OpenAI / OpenRouter). -->
            <h3 style="font-size: var(--font-size-xl, 16px); margin-bottom: 15px;"><?php echo htmlspecialchars(t('knowledge.settings.ai_chat_heading')); ?></h3>
            <?php renderAiSettingsPanel('knowledge_ai'); ?>

            <?php /* GH #525: house rules every Knowledge AI answer must follow - web chat and Ask AI. */ ?>
            <h3 style="font-size: var(--font-size-xl, 16px); margin: 25px 0 15px 0; padding-top: var(--space-5, 20px); border-top: 1px solid var(--border, #e0e0e0);"><?php echo htmlspecialchars(t('knowledge.settings.ai_rules_heading')); ?></h3>
            <form id="aiRulesForm">
                <div class="form-group">
                    <label for="aiRules"><?php echo htmlspecialchars(t('knowledge.settings.ai_rules_label')); ?></label>
                    <textarea id="aiRules" rows="6" maxlength="4000" placeholder="<?php echo htmlspecialchars(t('knowledge.settings.ai_rules_placeholder')); ?>"></textarea>
                    <small><?php echo htmlspecialchars(t('knowledge.settings.ai_rules_help')); ?></small>
                </div>
                <div class="form-actions">
                    <button type="submit" class="btn btn-primary"><?php echo htmlspecialchars(t('common.save')); ?></button>
                </div>
            </form>

            <?php /* #605 follow-up: the optional model that describes pictures in public articles,
                     so the web chat can choose a picture by what it shows. Without it the chat
                     still shows pictures, chosen by their alt text. */ ?>
            <h3 style="font-size: var(--font-size-xl, 16px); margin: var(--space-6, 24px) 0 var(--space-4, 16px) 0; padding-top: var(--space-5, 20px); border-top: 1px solid var(--border, #e0e0e0);"><?php echo htmlspecialchars(t('knowledge.settings.pic_desc_heading')); ?></h3>
            <p style="color: var(--text-muted, #666); margin-bottom: var(--space-4, 16px); font-size: var(--font-size-md, 13px);"><?php echo htmlspecialchars(t('knowledge.settings.pic_desc_intro')); ?></p>
            <?php renderAiSettingsPanel('knowledge_vision'); ?>
            <style>#picDescBtn:disabled { opacity: .5; cursor: default; }</style>
            <div class="form-group" id="picDescBox" style="margin-top: var(--space-4, 16px);">
                <label><?php echo htmlspecialchars(t('knowledge.settings.pic_desc_status_label')); ?></label>
                <div id="picDescStatus" style="margin-bottom: var(--space-2, 8px);"><?php echo htmlspecialchars(t('common.loading')); ?></div>
                <small id="picDescError" style="display:none; color: var(--danger, #c62828);"></small>
                <div class="form-actions">
                    <button type="button" class="btn btn-primary" id="picDescBtn"><?php echo htmlspecialchars(t('knowledge.settings.pic_desc_button')); ?></button>
                </div>
                <small><?php echo htmlspecialchars(t('knowledge.settings.pic_desc_help')); ?></small>
            </div>

            <!-- The assistant: judging whether a ticket contains an article, and
                 drafting it. Its own provider/model/key so the spend is its own
                 line on the bill — but it falls back to the chat key above if
                 left blank, so nobody has to configure two things to get going
                 (see writeupAiConfig() in includes/knowledge/writeup_ai.php). -->
            <h3 style="font-size: var(--font-size-xl, 16px); margin: 25px 0 15px 0; padding-top: var(--space-5, 20px); border-top: 1px solid var(--border, #e0e0e0);"><?php echo htmlspecialchars(t('knowledge.assistant.heading'), ENT_QUOTES, 'UTF-8'); ?></h3>
            <p style="color: var(--text-muted, #666); margin-bottom: 15px; font-size: var(--font-size-md, 13px);">
                    <?php echo htmlspecialchars(t('knowledge.assistant_ui.summary'), ENT_QUOTES, 'UTF-8'); ?>
            </p>
            <?php renderAiSettingsPanel('knowledge_writeup'); ?>

            <h4 style="font-size: var(--font-size-lg, 14px); margin: 22px 0 var(--space-3, 12px) 0;"><?php echo htmlspecialchars(t('knowledge.assistant_ui.thresholds'), ENT_QUOTES, 'UTF-8'); ?></h4>
            <form id="assistantSettingsForm">
                <div class="form-group">
                    <label for="gapMinCluster"><?php echo htmlspecialchars(t('knowledge.assistant_ui.frequency'), ENT_QUOTES, 'UTF-8'); ?></label>
                    <input type="number" id="gapMinCluster" min="2" max="50" step="1">
                    <small><?php echo htmlspecialchars(t('knowledge.assistant_ui.frequency_help'), ENT_QUOTES, 'UTF-8'); ?></small>
                </div>
                <div class="form-group">
                    <label for="gapLookback"><?php echo htmlspecialchars(t('knowledge.assistant_ui.lookback'), ENT_QUOTES, 'UTF-8'); ?></label>
                    <input type="number" id="gapLookback" min="7" max="730" step="1">
                    <small><?php echo htmlspecialchars(t('knowledge.assistant_ui.lookback_help'), ENT_QUOTES, 'UTF-8'); ?></small>
                </div>
                <div class="form-group">
                    <label for="gapArticleThreshold"><?php echo htmlspecialchars(t('knowledge.assistant_ui.coverage'), ENT_QUOTES, 'UTF-8'); ?></label>
                    <input type="number" id="gapArticleThreshold" min="0.3" max="0.95" step="0.01">
                    <small><?php echo htmlspecialchars(t('knowledge.assistant_ui.coverage_help'), ENT_QUOTES, 'UTF-8'); ?></small>
                </div>
                <div class="form-group">
                    <label for="gapClusterThreshold"><?php echo htmlspecialchars(t('knowledge.assistant_ui.similarity'), ENT_QUOTES, 'UTF-8'); ?></label>
                    <input type="number" id="gapClusterThreshold" min="0.5" max="0.99" step="0.01">
                    <small><?php echo htmlspecialchars(t('knowledge.assistant_ui.similarity_help'), ENT_QUOTES, 'UTF-8'); ?></small>
                </div>
                <?php /* Knowledge from web chats a person answered (Ed's idea, 5 Dec 2026). */ ?>
                <div class="form-group">
                    <label for="chatLearn"><?php echo htmlspecialchars(t('knowledge.settings.chat_learn_label')); ?></label>
                    <select id="chatLearn">
                        <option value="0"><?php echo htmlspecialchars(t('knowledge.settings.chat_learn_off')); ?></option>
                        <option value="1"><?php echo htmlspecialchars(t('knowledge.settings.chat_learn_on')); ?></option>
                    </select>
                    <small><?php echo htmlspecialchars(t('knowledge.settings.chat_learn_help')); ?></small>
                </div>
                <div class="form-group">
                    <label for="chatLearnAnswered"><?php echo htmlspecialchars(t('knowledge.settings.chat_learn_when_label')); ?></label>
                    <select id="chatLearnAnswered">
                        <option value="0"><?php echo htmlspecialchars(t('knowledge.settings.chat_learn_when_closed')); ?></option>
                        <option value="1"><?php echo htmlspecialchars(t('knowledge.settings.chat_learn_when_answered')); ?></option>
                    </select>
                </div>
                <div class="form-actions">
                    <button type="submit" class="btn btn-primary"><?php echo htmlspecialchars(t('common.save'), ENT_QUOTES, 'UTF-8'); ?></button>
                </div>
            </form>

            <!-- GH #449: the model that FINDS articles is set on the Embeddings tab, not here. -->
            <h3 style="font-size: var(--font-size-xl, 16px); margin: 25px 0 15px 0; padding-top: var(--space-5, 20px); border-top: 1px solid var(--border, #e0e0e0);"><?php echo htmlspecialchars(t('knowledge.settings.emb_pointer_heading')); ?></h3>
            <p class="emb-note"><?php echo htmlspecialchars(t('knowledge.settings.emb_pointer')); ?>
                <?php if (settingsTabVisible($visibleTabs, 'embeddings')): ?><a href="#" onclick="switchTab('embeddings'); return false;" style="color:var(--kb-accent,#8764b8);"><?php echo htmlspecialchars(t('knowledge.settings.emb_pointer_link')); ?></a><?php endif; ?></p>
        </div>

        <!-- Embeddings Tab -->
        <?php endif; ?>

        <?php if (settingsTabVisible($visibleTabs, 'embeddings')): ?>
        <div class="tab-content<?php echo $activeTabId === 'embeddings' ? ' active' : ''; ?>" id="embeddings-tab" data-capability="<?php echo capKey(Cap::KNOWLEDGE_EMBEDDINGS); ?>">
            <div class="section-header">
                <h2><?php echo htmlspecialchars(t('knowledge.settings.embeddings_heading')); ?></h2>
            </div>
            <p style="color: var(--text-muted, #666); margin-bottom: var(--space-5, 20px);"><?php echo htmlspecialchars(t('knowledge.settings.embeddings_intro')); ?></p>

            <!-- Which model makes them (GH #449) - api/knowledge/embedding_settings.php -->
            <h3 style="font-size: var(--font-size-xl, 16px); margin: 0 0 6px 0;"><?php echo htmlspecialchars(t('knowledge.settings.emb_model_heading')); ?></h3>
            <p class="emb-note"><?php echo htmlspecialchars(t('knowledge.settings.emb_model_intro')); ?></p>
            <div class="emb-fields">
                <div class="form-group">
                    <label for="embProvider"><?php echo htmlspecialchars(t('knowledge.settings.emb_provider')); ?></label>
                    <select id="embProvider" onchange="embSyncProvider(); embLoadModels();">
                        <option value="openai"><?php echo htmlspecialchars(t('knowledge.settings.emb_prov_openai')); ?></option>
                        <option value="azure"><?php echo htmlspecialchars(t('knowledge.settings.emb_prov_azure')); ?></option>
                        <option value="openai_compatible"><?php echo htmlspecialchars(t('knowledge.settings.emb_prov_compatible')); ?></option>
                    </select>
                </div>
                <div class="form-group emb-azure">
                    <label for="embAzEndpoint"><?php echo htmlspecialchars(t('knowledge.settings.emb_azure_endpoint')); ?></label>
                    <input type="text" id="embAzEndpoint" autocomplete="off" placeholder="https://my-resource.openai.azure.com">
                </div>
                <div class="form-group emb-azure">
                    <label for="embAzDeployment"><?php echo htmlspecialchars(t('knowledge.settings.emb_azure_deployment')); ?></label>
                    <input type="text" id="embAzDeployment" autocomplete="off">
                </div>
                <div class="form-group emb-azure">
                    <label for="embAzVersion"><?php echo htmlspecialchars(t('knowledge.settings.emb_azure_version')); ?></label>
                    <input type="text" id="embAzVersion" autocomplete="off" placeholder="2024-02-01">
                </div>
                <div class="form-group emb-compat">
                    <label for="embBaseUrl"><?php echo htmlspecialchars(t('knowledge.settings.emb_base_url')); ?></label>
                    <input type="text" id="embBaseUrl" autocomplete="off" placeholder="http://localhost:11434/v1" onchange="embLoadModels()">
                    <small><?php echo htmlspecialchars(t('knowledge.settings.emb_base_url_hint')); ?></small>
                </div>
                <div class="form-group">
                    <label for="embKey" id="embKeyLabel"><?php echo htmlspecialchars(t('knowledge.settings.emb_key')); ?></label>
                    <input type="password" id="embKey" autocomplete="new-password" onchange="embLoadModels()">
                    <small id="embKeyHint"></small>
                    <label style="display:flex; gap:6px; align-items:center; font-weight:normal; margin-top:6px;" id="embClearWrap"><input type="checkbox" id="embClearKey"> <?php echo htmlspecialchars(t('knowledge.settings.emb_clear_key')); ?></label>
                </div>
                <div class="form-group">
                    <label for="embModel" id="embModelLabel"><?php echo htmlspecialchars(t('knowledge.settings.emb_model')); ?></label>
                    <div class="emb-model-row">
                        <select id="embModel"></select>
                        <button type="button" class="btn btn-secondary" onclick="embLoadModels()"><?php echo htmlspecialchars(t('knowledge.settings.emb_refresh')); ?></button>
                    </div>
                    <small id="embModelHint"><?php echo htmlspecialchars(t('knowledge.settings.emb_model_hint')); ?></small>
                </div>
            </div>
            <div style="display:flex; flex-wrap:wrap; gap:var(--space-2, 8px); align-items:center; margin-bottom: var(--space-6, 24px);">
                <button type="button" class="btn btn-primary" id="embSave" onclick="embSave()"><?php echo htmlspecialchars(t('knowledge.settings.save')); ?></button>
                <button type="button" class="btn btn-secondary" id="embTest" onclick="embTest()"><?php echo htmlspecialchars(t('knowledge.settings.emb_test')); ?></button>
                <span class="emb-msg" id="embMsg"></span>
            </div>

            <div id="embeddingStatus" style="padding: 15px; background: var(--surface-2, #f9f9f9); border-radius: var(--radius-md, 6px); margin-bottom: var(--space-5, 20px);">
                <div style="display: flex; justify-content: space-between; align-items: center;">
                    <div>
                        <strong><?php echo htmlspecialchars(t('knowledge.settings.embedding_status')); ?></strong>
                        <div id="embeddingStats" style="margin-top: 5px; color: var(--text-muted, #666); font-size: var(--font-size-md, 13px);"><?php echo htmlspecialchars(t('knowledge.settings.embed_loading')); ?></div>
                        <div id="embeddingBlocked" style="margin-top: 6px; color: var(--warning-text, #856404); font-size: var(--font-size-md, 13px); display: none;"></div>
                    </div>
                    <button type="button" class="btn btn-primary" id="generateEmbeddingsBtn" onclick="generateEmbeddings()"><?php echo htmlspecialchars(t('knowledge.settings.generate')); ?></button>
                </div>
            </div>

            <div id="embeddingProgress" style="display: none;">
                <div style="margin-bottom: 10px;">
                    <span id="embeddingProgressText"><?php echo htmlspecialchars(t('knowledge.settings.processing')); ?></span>
                </div>
                <div style="background: var(--border, #e0e0e0); border-radius: var(--radius-sm, 4px); height: 8px; overflow: hidden;">
                    <div id="embeddingProgressBar" style="background: var(--kb-accent, #8764b8); height: 100%; width: 0%; transition: width 0.3s;"></div>
                </div>
            </div>

            <div class="test-result" id="embeddingResult"></div>
        </div>

        <!-- Recycle Bin Tab -->
        <?php endif; ?>

        <?php if (settingsTabVisible($visibleTabs, 'recycle-bin')): ?>
        <div class="tab-content<?php echo $activeTabId === 'recycle-bin' ? ' active' : ''; ?>" id="recycle-bin-tab" data-capability="<?php echo capKey(Cap::KNOWLEDGE_RECYCLE_BIN); ?>">
            <div class="section-header">
                <h2><?php echo htmlspecialchars(t('knowledge.settings.recycle_heading')); ?></h2>
            </div>
            <p style="color: var(--text-muted, #666); margin-bottom: var(--space-5, 20px);"><?php echo htmlspecialchars(t('knowledge.settings.recycle_intro')); ?></p>
            <form id="recycleBinSettingsForm">
                <div class="form-group">
                    <label for="recycleBinDays"><?php echo htmlspecialchars(t('knowledge.settings.recycle_days_label')); ?></label>
                    <input type="number" id="recycleBinDays" min="0" max="999" value="30" style="max-width: 200px;">
                    <small><?php echo htmlspecialchars(t('knowledge.settings.recycle_days_help')); ?></small>
                </div>
                <div class="form-actions">
                    <button type="submit" class="btn btn-primary"><?php echo htmlspecialchars(t('knowledge.settings.save')); ?></button>
                </div>
            </form>
        </div>

        <!-- Left panel tab — per-analyst preference -->
        <?php endif; ?>

        <!-- Images uploaded through the API (GH #417) -->
        <?php if (settingsTabVisible($visibleTabs, 'images')):
            require_once '../../includes/services/knowledge_images.php';
            $kbImgMb = intdiv(KnowledgeImageService::maxBytes(connectToDatabase()), 1048576);
            // Per choice, what PHP must allow - one formula, in the service, for the page and the API.
            $kbImgFit = [];
            foreach (KnowledgeImageService::SIZE_CHOICES_MB as $mb) $kbImgFit[$mb] = KnowledgeImageService::serverFit($mb * 1048576);
        ?>
        <div class="tab-content<?php echo $activeTabId === 'images' ? ' active' : ''; ?>" id="images-tab" data-capability="<?php echo capKey(Cap::KNOWLEDGE_MANAGE); ?>">
            <div class="section-header">
                <h2><?php echo htmlspecialchars(t('knowledge.settings.images_heading')); ?></h2>
            </div>
            <p style="color: var(--text-muted, #666); margin-bottom: var(--space-5, 20px);"><?php echo htmlspecialchars(t('knowledge.settings.images_intro')); ?></p>
            <form id="kbImagesForm">
                <div class="form-group">
                    <label for="kbImageMaxMb"><?php echo htmlspecialchars(t('knowledge.settings.images_max_label')); ?></label>
                    <select id="kbImageMaxMb" style="max-width: 200px;">
                        <?php foreach (KnowledgeImageService::SIZE_CHOICES_MB as $mb): ?>
                            <option value="<?php echo $mb; ?>"<?php echo $mb === $kbImgMb ? ' selected' : ''; ?>><?php echo htmlspecialchars(t($mb * 1048576 === KnowledgeImageService::MAX_BYTES ? 'knowledge.settings.images_size_default' : 'knowledge.settings.images_size', ['n' => $mb])); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <!-- Whether PHP on THIS server can take an image of the chosen size. -->
                <div id="kbImagesServer"></div>
                <div class="form-group">
                    <small><?php echo htmlspecialchars(t('knowledge.settings.images_server_note')); ?></small>
                    <small style="display:block; margin-top:6px;"><?php echo htmlspecialchars(t('knowledge.settings.images_api_note')); ?></small>
                </div>
                <div class="form-actions">
                    <button type="submit" class="btn btn-primary"><?php echo htmlspecialchars(t('knowledge.settings.save')); ?></button>
                </div>
            </form>
            <script>window.KB_IMAGE_FIT = <?php echo json_encode($kbImgFit); ?>;</script>
        </div>
        <?php endif; ?>

        <!-- Review reminders (GH #469) -->
        <?php if (settingsTabVisible($visibleTabs, 'reviews')):
            require_once '../../includes/knowledge/review_reminders.php';
            $kbRevConn = connectToDatabase();
            $kbRev = knowledgeReviewReminderSettings($kbRevConn);
            $kbRevAnalysts = $kbRevConn->query("SELECT id, full_name FROM analysts WHERE is_active = 1 ORDER BY full_name")->fetchAll(PDO::FETCH_ASSOC);
        ?>
        <div class="tab-content<?php echo $activeTabId === 'reviews' ? ' active' : ''; ?>" id="reviews-tab" data-capability="<?php echo capKey(Cap::KNOWLEDGE_MANAGE); ?>">
            <div class="section-header">
                <h2><?php echo htmlspecialchars(t('knowledge.settings.reviews_heading')); ?></h2>
            </div>
            <p style="color: var(--text-muted, #666); margin-bottom: var(--space-5, 20px);"><?php echo htmlspecialchars(t('knowledge.settings.reviews_intro')); ?></p>
            <form id="kbReviewsForm">
                <div class="form-group">
                    <label for="kbReviewMode"><?php echo htmlspecialchars(t('knowledge.settings.reviews_mode_label')); ?></label>
                    <select id="kbReviewMode" style="max-width: 320px;">
                        <?php foreach (KB_REVIEW_MODES as $m): ?>
                            <option value="<?php echo $m; ?>"<?php echo $kbRev['mode'] === $m ? ' selected' : ''; ?>><?php echo htmlspecialchars(t('knowledge.settings.reviews_mode_' . $m)); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label for="kbReviewWarn"><?php echo htmlspecialchars(t('knowledge.settings.reviews_warn_label')); ?></label>
                    <select id="kbReviewWarn" style="max-width: 320px;">
                        <?php foreach (KB_REVIEW_WARN_DAYS as $d): ?>
                            <option value="<?php echo $d; ?>"<?php echo $kbRev['warn'] === (int)$d ? ' selected' : ''; ?>><?php echo htmlspecialchars($d === '0' ? t('knowledge.settings.reviews_warn_none') : t('knowledge.settings.reviews_warn_days', ['n' => (int)$d])); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label for="kbReviewUnowned"><?php echo htmlspecialchars(t('knowledge.settings.reviews_unowned_label')); ?></label>
                    <select id="kbReviewUnowned" style="max-width: 320px;">
                        <option value=""><?php echo htmlspecialchars(t('knowledge.settings.reviews_unowned_nobody')); ?></option>
                        <?php foreach ($kbRevAnalysts as $a): ?>
                            <option value="<?php echo (int)$a['id']; ?>"<?php echo $kbRev['unowned'] === (int)$a['id'] ? ' selected' : ''; ?>><?php echo htmlspecialchars((string)$a['full_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small><?php echo htmlspecialchars(t('knowledge.settings.reviews_unowned_help')); ?></small>
                </div>
                <div class="form-group">
                    <small><?php echo htmlspecialchars(t('knowledge.settings.reviews_job_note')); ?></small>
                </div>
                <div class="form-actions">
                    <button type="submit" class="btn btn-primary"><?php echo htmlspecialchars(t('knowledge.settings.save')); ?></button>
                </div>
            </form>
        </div>
        <?php endif; ?>

        <!-- When a version is kept (GH #465) -->
        <?php if (settingsTabVisible($visibleTabs, 'versions')):
            $kbAutoVer = (string)connectToDatabase()->query("SELECT setting_value FROM system_settings WHERE setting_key = 'knowledge_auto_version'")->fetchColumn() === '1';
        ?>
        <div class="tab-content<?php echo $activeTabId === 'versions' ? ' active' : ''; ?>" id="versions-tab" data-capability="<?php echo capKey(Cap::KNOWLEDGE_MANAGE); ?>">
            <div class="section-header">
                <h2><?php echo htmlspecialchars(t('knowledge.settings.versions_heading')); ?></h2>
            </div>
            <p style="color: var(--text-muted, #666); margin-bottom: var(--space-5, 20px);"><?php echo htmlspecialchars(t('knowledge.settings.versions_intro')); ?></p>
            <form id="kbVersionsForm">
                <div class="form-group">
                    <label for="kbAutoVersion"><?php echo htmlspecialchars(t('knowledge.settings.versions_label')); ?></label>
                    <select id="kbAutoVersion" style="max-width: 420px;">
                        <option value="0"<?php echo $kbAutoVer ? '' : ' selected'; ?>><?php echo htmlspecialchars(t('knowledge.settings.versions_ticked')); ?></option>
                        <option value="1"<?php echo $kbAutoVer ? ' selected' : ''; ?>><?php echo htmlspecialchars(t('knowledge.settings.versions_every')); ?></option>
                    </select>
                    <small><?php echo htmlspecialchars(t('knowledge.settings.versions_help')); ?></small>
                </div>
                <div class="form-actions">
                    <button type="submit" class="btn btn-primary"><?php echo htmlspecialchars(t('knowledge.settings.save')); ?></button>
                </div>
            </form>
        </div>
        <?php endif; ?>

        <!-- Information classification (GH #640) -->
        <?php if (settingsTabVisible($visibleTabs, 'classifications')): ?>
        <div class="tab-content<?php echo $activeTabId === 'classifications' ? ' active' : ''; ?>" id="classifications-tab" data-capability="<?php echo capKey(Cap::KNOWLEDGE_MANAGE); ?>">
            <div class="section-header">
                <h2><?php echo htmlspecialchars(t('knowledge.class.heading')); ?></h2>
                <button type="button" class="btn btn-primary" id="kbClassAdd"><?php echo htmlspecialchars(t('knowledge.class.add')); ?></button>
            </div>
            <p style="color: var(--text-muted); margin-bottom: var(--space-4, 16px);"><?php echo htmlspecialchars(t('knowledge.class.intro')); ?></p>
            <p class="kb-class-note" id="kbClassNotReady" hidden><?php echo htmlspecialchars(t('knowledge.class.not_ready')); ?></p>
            <div class="form-group">
                <label class="kb-class-switch"><input type="checkbox" id="kbClassOn"> <?php echo htmlspecialchars(t('knowledge.class.use')); ?></label>
                <small><?php echo htmlspecialchars(t('knowledge.class.use_hint')); ?></small>
            </div>
            <table class="kb-class-table">
                <thead><tr><th><?php echo htmlspecialchars(t('knowledge.class.col_name')); ?></th><th><?php echo htmlspecialchars(t('knowledge.class.col_articles')); ?></th><th><?php echo htmlspecialchars(t('knowledge.class.col_offered')); ?></th><th></th></tr></thead>
                <tbody id="kbClassRows"></tbody>
            </table>
        </div>
        <div class="modal" id="kbClassModal" aria-hidden="true">
            <div class="modal-content kb-class-modal">
                <div class="modal-header" id="kbClassTitle"></div>
                <div class="modal-body">
                    <input type="hidden" id="kbClassId">
                    <div class="form-group"><label for="kbClassName"><?php echo htmlspecialchars(t('knowledge.class.name')); ?></label><input type="text" id="kbClassName" maxlength="60" autocomplete="off"></div>
                    <div class="form-group"><label for="kbClassColour"><?php echo htmlspecialchars(t('knowledge.class.colour')); ?></label><select id="kbClassColour"></select></div>
                    <label class="kb-class-switch"><input type="checkbox" id="kbClassActive" checked> <?php echo htmlspecialchars(t('knowledge.class.active')); ?></label>
                    <small class="kb-class-hint"><?php echo htmlspecialchars(t('knowledge.class.active_hint')); ?></small>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" id="kbClassCancel"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                    <button type="button" class="btn btn-primary" id="kbClassSave"><?php echo htmlspecialchars(t('knowledge.settings.save')); ?></button>
                </div>
            </div>
        </div>
        <script src="../../assets/js/knowledge-classifications.js?v=1"></script>
        <?php endif; ?>

        <!-- What article cards and rows show (GH #481) -->
        <?php if (settingsTabVisible($visibleTabs, 'display')):
            $kbPersonStmt = connectToDatabase()->query("SELECT setting_value FROM system_settings WHERE setting_key = 'knowledge_list_person'");
            $kbPerson = (string)$kbPersonStmt->fetchColumn();
            if (!in_array($kbPerson, ['author', 'owner', 'both'], true)) $kbPerson = 'author';
        ?>
        <div class="tab-content<?php echo $activeTabId === 'display' ? ' active' : ''; ?>" id="display-tab" data-capability="<?php echo capKey(Cap::KNOWLEDGE_MANAGE); ?>">
            <div class="section-header">
                <h2><?php echo htmlspecialchars(t('knowledge.settings.display_heading')); ?></h2>
            </div>
            <p style="color: var(--text-muted, #666); margin-bottom: var(--space-5, 20px);"><?php echo htmlspecialchars(t('knowledge.settings.display_intro')); ?></p>
            <form id="kbDisplayForm">
                <div class="form-group">
                    <label for="kbListPerson"><?php echo htmlspecialchars(t('knowledge.settings.display_person_label')); ?></label>
                    <select id="kbListPerson" style="max-width: 320px;">
                        <?php foreach (['author', 'owner', 'both'] as $p): ?>
                            <option value="<?php echo $p; ?>"<?php echo $kbPerson === $p ? ' selected' : ''; ?>><?php echo htmlspecialchars(t('knowledge.settings.display_person_' . $p)); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small><?php echo htmlspecialchars(t('knowledge.settings.display_person_help')); ?></small>
                </div>
                <div class="form-actions">
                    <button type="submit" class="btn btn-primary"><?php echo htmlspecialchars(t('knowledge.settings.save')); ?></button>
                </div>
            </form>
        </div>
        <?php endif; ?>

        <?php if (settingsTabVisible($visibleTabs, 'permissions')): ?>
        <div class="tab-content<?php echo $activeTabId === 'permissions' ? ' active' : ''; ?>" id="permissions-tab" data-capability="<?php echo capKey(Cap::KNOWLEDGE_MANAGE); ?>">
            <div class="section-header">
                <h2><?php echo htmlspecialchars(t('knowledge.settings.perm_model_heading')); ?></h2>
            </div>
            <p style="color: var(--text-muted, #666); margin-bottom: var(--space-5, 20px);"><?php echo htmlspecialchars(t('knowledge.settings.perm_model_intro')); ?></p>

            <form id="permModelForm" autocomplete="off" onsubmit="event.preventDefault();">
                <div class="form-group">
                    <label style="display: block; padding: 10px 14px; border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px); margin-bottom: var(--space-2, 8px); cursor: pointer;">
                        <input type="radio" name="kbPermModel" value="containers" onchange="previewPermModel(this.value)">
                        <strong><?php echo htmlspecialchars(t('knowledge.settings.perm_containers_title')); ?></strong>
                        <span style="display: block; font-size: var(--font-size-sm, 12px); color: var(--text-dim, #777); margin-top: var(--space-1, 4px); margin-left: 22px;">
                            <?php echo htmlspecialchars(t('knowledge.settings.perm_containers_desc')); ?>
                        </span>
                    </label>
                    <label style="display: block; padding: 10px 14px; border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px); cursor: pointer;">
                        <input type="radio" name="kbPermModel" value="filing" onchange="previewPermModel(this.value)">
                        <strong><?php echo htmlspecialchars(t('knowledge.settings.perm_filing_title')); ?></strong>
                        <span style="display: block; font-size: var(--font-size-sm, 12px); color: var(--text-dim, #777); margin-top: var(--space-1, 4px); margin-left: 22px;">
                            <?php echo htmlspecialchars(t('knowledge.settings.perm_filing_desc')); ?>
                        </span>
                    </label>
                </div>

                <!-- What the change would actually do, counted, BEFORE anything
                     is written. This setting changes who can read live documents
                     with no per-document change to point at, so a bare "are you
                     sure?" would be asking about something nobody can see. -->
                <div id="permModelPreview" class="kb-perm-preview" style="display:none;"></div>

                <div class="form-actions">
                    <button type="button" class="btn btn-primary" id="permModelApply" style="display:none;" onclick="applyPermModel()">
                        <?php echo htmlspecialchars(t('knowledge.settings.save')); ?>
                    </button>
                </div>
            </form>
        </div>
        <?php endif; ?>

        <!-- Left panel — per-analyst display preference; no capability. -->
        <div class="tab-content<?php echo $activeTabId === 'left-panel' ? ' active' : ''; ?>" id="left-panel-tab" data-capability="none">
            <div class="section-header">
                <h2><?php echo htmlspecialchars(t('knowledge.settings.left_panel_heading')); ?></h2>
            </div>
            <p style="color: var(--text-muted, #666); margin-bottom: var(--space-5, 20px);"><?php echo htmlspecialchars(t('knowledge.settings.left_panel_intro')); ?></p>

            <form id="leftPanelForm" autocomplete="off" onsubmit="event.preventDefault();">
                <div class="form-group">
                    <label style="display: block; margin-bottom: 10px; font-weight: 500; color: var(--text, #333);"><?php echo htmlspecialchars(t('knowledge.settings.visibility')); ?></label>
                    <label style="display: block; padding: 10px 14px; border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px); margin-bottom: var(--space-2, 8px); cursor: pointer;">
                        <input type="radio" name="kbSidebarMode" value="always" onchange="saveSidebarMode(this.value)">
                        <strong><?php echo htmlspecialchars(t('knowledge.settings.always_title')); ?></strong>
                        <span style="display: block; font-size: var(--font-size-sm, 12px); color: var(--text-dim, #777); margin-top: var(--space-1, 4px); margin-left: 22px;">
                            <?php echo htmlspecialchars(t('knowledge.settings.always_desc')); ?>
                        </span>
                    </label>
                    <label style="display: block; padding: 10px 14px; border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px); cursor: pointer;">
                        <input type="radio" name="kbSidebarMode" value="hover" onchange="saveSidebarMode(this.value)">
                        <strong><?php echo htmlspecialchars(t('knowledge.settings.hover_title')); ?></strong>
                        <span style="display: block; font-size: var(--font-size-sm, 12px); color: var(--text-dim, #777); margin-top: var(--space-1, 4px); margin-left: 22px;">
                            <?php echo htmlspecialchars(t('knowledge.settings.hover_desc')); ?>
                        </span>
                    </label>
                </div>

                <!-- WHERE you browse folders. The left panel already carries
                     search, folders, tags, buttons and the bin; folders are the
                     newest and largest thing on it, so being able to move them
                     out is the point of this setting. -->
                <div class="form-group" style="margin-top: var(--space-6, 24px);">
                    <label style="display: block; margin-bottom: 10px; font-weight: 500; color: var(--text, #333);"><?php echo htmlspecialchars(t('knowledge.settings.browse_heading')); ?></label>
                    <label style="display: block; padding: 10px 14px; border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px); margin-bottom: var(--space-2, 8px); cursor: pointer;">
                        <input type="radio" name="kbBrowseMode" value="panel" onchange="saveBrowseMode(this.value)">
                        <strong><?php echo htmlspecialchars(t('knowledge.settings.browse_panel_title')); ?></strong>
                        <span style="display: block; font-size: var(--font-size-sm, 12px); color: var(--text-dim, #777); margin-top: var(--space-1, 4px); margin-left: 22px;">
                            <?php echo htmlspecialchars(t('knowledge.settings.browse_panel_desc')); ?>
                        </span>
                    </label>
                    <label style="display: block; padding: 10px 14px; border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px); cursor: pointer;">
                        <input type="radio" name="kbBrowseMode" value="explorer" onchange="saveBrowseMode(this.value)">
                        <strong><?php echo htmlspecialchars(t('knowledge.settings.browse_explorer_title')); ?></strong>
                        <span style="display: block; font-size: var(--font-size-sm, 12px); color: var(--text-dim, #777); margin-top: var(--space-1, 4px); margin-left: 22px;">
                            <?php echo htmlspecialchars(t('knowledge.settings.browse_explorer_desc')); ?>
                        </span>
                    </label>
                </div>

                <!-- GH #478: the table of contents beside a long article. Personal, like the
                     two above - some people read top to bottom and want the width back. -->
                <div class="form-group" style="margin-top: var(--space-6, 24px);">
                    <label style="display: block; margin-bottom: 10px; font-weight: 500; color: var(--text, #333);"><?php echo htmlspecialchars(t('knowledge.settings.toc_heading')); ?></label>
                    <label style="display: block; padding: 10px 14px; border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px); margin-bottom: var(--space-2, 8px); cursor: pointer;">
                        <input type="radio" name="kbToc" value="show" onchange="saveTocPref(this.value)">
                        <strong><?php echo htmlspecialchars(t('knowledge.settings.toc_show_title')); ?></strong>
                        <span style="display: block; font-size: var(--font-size-sm, 12px); color: var(--text-dim, #777); margin-top: var(--space-1, 4px); margin-left: 22px;">
                            <?php echo htmlspecialchars(t('knowledge.settings.toc_show_desc')); ?>
                        </span>
                    </label>
                    <label style="display: block; padding: 10px 14px; border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px); cursor: pointer;">
                        <input type="radio" name="kbToc" value="hide" onchange="saveTocPref(this.value)">
                        <strong><?php echo htmlspecialchars(t('knowledge.settings.toc_hide_title')); ?></strong>
                        <span style="display: block; font-size: var(--font-size-sm, 12px); color: var(--text-dim, #777); margin-top: var(--space-1, 4px); margin-left: 22px;">
                            <?php echo htmlspecialchars(t('knowledge.settings.toc_hide_desc')); ?>
                        </span>
                    </label>
                </div>
            </form>
        </div>
    </div>

    <script>
        const API_BASE = '../../api/knowledge/';

        // Switch tabs
        function switchTab(tab) {
            document.querySelectorAll('.tab').forEach(t => t.classList.remove('active'));
            const btn = document.querySelector('.tab[data-tab="' + tab + '"]');
            if (btn) btn.classList.add('active');
            document.querySelectorAll('.tab-content').forEach(c => c.classList.remove('active'));
            document.getElementById(tab + '-tab').classList.add('active');
            // Lazy-load the Left panel preference the first time the tab opens.
            if (tab === 'left-panel') { loadSidebarMode(); loadBrowseMode(); loadTocPref(); }
        }

        // --- Left panel preference ------------------------------------
        // Matches the process-mapper pattern from #324: 'always' vs 'hover',
        // stored per-analyst via user_preferences. The main knowledge page
        // (assets/js/knowledge.js) reads the same key on load and applies a
        // .sidebar-hover class to the .knowledge-container.
        const SIDEBAR_MODE_KEY = 'knowledge_sidebar_mode';
        let sidebarModeLoaded = false;
        async function loadSidebarMode() {
            if (sidebarModeLoaded) return;
            sidebarModeLoaded = true;
            try {
                const r = await fetch('../../api/system/get_user_preference.php?key=' + encodeURIComponent(SIDEBAR_MODE_KEY), { credentials: 'same-origin' });
                const d = await r.json();
                const mode = (d.success && (d.value === 'always' || d.value === 'hover')) ? d.value : 'always';
                document.querySelectorAll('input[name="kbSidebarMode"]').forEach(i => { i.checked = (i.value === mode); });
            } catch (e) {
                const first = document.querySelector('input[name="kbSidebarMode"][value="always"]');
                if (first) first.checked = true;
            }
        }

        // ── The folder permission model ────────────────────────────────────
        // Nothing is saved by picking a radio. Choosing shows what the change
        // would DO — counted, per person — and only then offers to apply it.
        // This is the one setting in the module that changes who can read live
        // documents, with no per-document change to point at afterwards, so a
        // bare "are you sure?" would be asking about something invisible.
        let permModelCurrent = 'containers';

        async function loadPermModel() {
            try {
                const r = await fetch('../../api/knowledge/permission_model.php?action=get');
                const d = await r.json();
                if (!d.success) return;
                permModelCurrent = d.model;
                const el = document.querySelector(`input[name="kbPermModel"][value="${d.model}"]`);
                if (el) el.checked = true;
            } catch (e) { /* leave both unticked rather than showing a guess as fact */ }
        }

        async function previewPermModel(model) {
            const box = document.getElementById('permModelPreview');
            const btn = document.getElementById('permModelApply');
            if (model === permModelCurrent) { box.style.display = 'none'; btn.style.display = 'none'; return; }

            box.style.display = '';
            box.className = 'kb-perm-preview';
            box.textContent = '…';
            btn.style.display = 'none';
            try {
                const r = await fetch('../../api/knowledge/permission_model.php?action=preview&model=' + encodeURIComponent(model));
                const d = await r.json();
                if (!d.success) { box.textContent = d.error || window.t('knowledge.assistant_ui.preview_failed'); return; }

                if (!d.gain && !d.lose) {
                    box.textContent = '<?php echo addslashes(t('knowledge.settings.perm_preview_none')); ?>';
                } else {
                    const parts = [];
                    if (d.gain) parts.push('<?php echo addslashes(t('knowledge.settings.perm_preview_gain')); ?>'.replace('{count}', d.gain));
                    if (d.lose) parts.push('<?php echo addslashes(t('knowledge.settings.perm_preview_lose')); ?>'.replace('{count}', d.lose));
                    box.textContent = parts.join(' ');
                    // Gaining access is the direction worth colouring: it is the
                    // one that discloses rather than merely inconveniences.
                    box.className = 'kb-perm-preview' + (d.gain ? ' is-widening' : '');
                }
                if (d.capped) {
                    box.textContent += ' <?php echo addslashes(t('knowledge.settings.perm_preview_capped')); ?>'.replace('{count}', d.sampled);
                }
                btn.style.display = '';
            } catch (e) {
                box.textContent = window.t('knowledge.assistant_ui.preview_failed');
            }
        }

        async function applyPermModel() {
            const chosen = document.querySelector('input[name="kbPermModel"]:checked');
            if (!chosen) return;
            try {
                const r = await fetch('../../api/knowledge/permission_model.php', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ action: 'set', model: chosen.value })
                });
                const d = await r.json();
                if (!d.success) { showToast(d.error || window.t('knowledge.assistant_ui.save_failed'), 'error'); return; }
                permModelCurrent = d.model;
                document.getElementById('permModelPreview').style.display = 'none';
                document.getElementById('permModelApply').style.display = 'none';
                showToast('<?php echo addslashes(t('knowledge.settings.perm_saved')); ?>', 'success');
            } catch (e) { showToast(window.t('knowledge.assistant_ui.save_failed'), 'error'); }
        }

        document.addEventListener('DOMContentLoaded', loadPermModel);

        async function saveSidebarMode(value) {
            if (value !== 'always' && value !== 'hover') return;
            try {
                const r = await fetch('../../api/system/set_user_preference.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ key: SIDEBAR_MODE_KEY, value: value })
                });
                const d = await r.json();
                if (d.success) showToast(window.t('knowledge.settings.toast_saved'), 'success');
            } catch (e) { /* no-op */ }
        }

        // Where folders are browsed. Same shape as the sidebar mode above; both
        // are per-analyst display preferences rather than install settings,
        // because two people sharing a service desk genuinely disagree about
        // this and neither is wrong.
        const BROWSE_MODE_KEY = 'knowledge_browse_mode';
        async function loadBrowseMode() {
            try {
                const r = await fetch('../../api/system/get_user_preference.php?key=' + encodeURIComponent(BROWSE_MODE_KEY), { credentials: 'same-origin' });
                const d = await r.json();
                const mode = (d.success && d.value === 'explorer') ? 'explorer' : 'panel';
                document.querySelectorAll('input[name="kbBrowseMode"]').forEach(i => { i.checked = (i.value === mode); });
            } catch (e) {
                const first = document.querySelector('input[name="kbBrowseMode"][value="panel"]');
                if (first) first.checked = true;
            }
        }
        async function saveBrowseMode(value) {
            if (value !== 'panel' && value !== 'explorer') return;
            try {
                const r = await fetch('../../api/system/set_user_preference.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ key: BROWSE_MODE_KEY, value: value })
                });
                const d = await r.json();
                if (d.success) showToast(window.t('knowledge.settings.toast_saved'), 'success');
            } catch (e) { /* no-op */ }
        }

        // GH #478: the table of contents beside a long article - on unless switched off.
        const TOC_KEY = 'knowledge_article_toc';
        async function loadTocPref() {
            let value = 'show';
            try {
                const r = await fetch('../../api/system/get_user_preference.php?key=' + encodeURIComponent(TOC_KEY), { credentials: 'same-origin' });
                const d = await r.json();
                if (d.success && d.value === 'hide') value = 'hide';
            } catch (e) { /* the default */ }
            document.querySelectorAll('input[name="kbToc"]').forEach(i => { i.checked = (i.value === value); });
        }
        async function saveTocPref(value) {
            if (value !== 'show' && value !== 'hide') return;
            try {
                const r = await fetch('../../api/system/set_user_preference.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ key: TOC_KEY, value: value })
                });
                const d = await r.json();
                if (d.success) showToast(window.t('knowledge.settings.toast_saved'), 'success');
            } catch (e) { /* no-op */ }
        }

        // Load settings on page load
        document.addEventListener('DOMContentLoaded', function() {
            loadMailboxes();
            loadSettings();
            // An analyst with no Knowledge settings rights lands straight on the personal tab,
            // which switchTab() never ran for - so its choices showed nothing ticked.
            const personal = document.getElementById('left-panel-tab');
            if (personal && personal.classList.contains('active')) { loadSidebarMode(); loadBrowseMode(); loadTocPref(); }
        });

        function toggleEmailMethod(method) {
            // Update radio option styling
            document.querySelectorAll('.radio-option').forEach(opt => opt.classList.remove('selected'));

            if (method === 'smtp') {
                document.getElementById('optionSmtp').classList.add('selected');
                document.getElementById('smtpSettings').classList.add('active');
                document.getElementById('mailboxSettings').classList.remove('active');
            } else if (method === 'mailbox') {
                document.getElementById('optionMailbox').classList.add('selected');
                document.getElementById('smtpSettings').classList.remove('active');
                document.getElementById('mailboxSettings').classList.add('active');
            } else {
                document.getElementById('optionDisabled').classList.add('selected');
                document.getElementById('smtpSettings').classList.remove('active');
                document.getElementById('mailboxSettings').classList.remove('active');
            }
        }

        function toggleSmtpAuth() {
            const authRequired = document.getElementById('smtpAuth').value === 'yes';
            document.getElementById('smtpAuthFields').style.display = authRequired ? 'block' : 'none';
        }

        async function loadMailboxes() {
            try {
                const response = await fetch('../../api/tickets/get_mailboxes.php');
                const data = await response.json();

                const select = document.getElementById('selectedMailbox');
                select.innerHTML = '<option value="">' + window.t('knowledge.settings.mailbox_default') + '</option>';

                if (data.success && data.mailboxes) {
                    data.mailboxes.forEach(mailbox => {
                        const option = document.createElement('option');
                        option.value = mailbox.id;
                        option.textContent = `${mailbox.name} (${mailbox.mailbox_email})`;
                        select.appendChild(option);
                    });
                }
            } catch (error) {
                console.error('Error loading mailboxes:', error);
            }
        }

        async function loadSettings() {
            try {
                const response = await fetch(API_BASE + 'get_email_settings.php');
                const data = await response.json();

                if (data.success && data.settings) {
                    const s = data.settings;

                    // Set email method
                    const method = s.email_method || 'disabled';
                    document.querySelector(`input[name="email_method"][value="${method}"]`).checked = true;
                    toggleEmailMethod(method);

                    // Set SMTP fields
                    document.getElementById('smtpHost').value = s.smtp_host || '';
                    document.getElementById('smtpPort').value = s.smtp_port || '587';
                    document.getElementById('smtpEncryption').value = s.smtp_encryption || 'tls';
                    document.getElementById('smtpAuth').value = s.smtp_auth || 'yes';
                    document.getElementById('smtpUsername').value = s.smtp_username || '';
                    // Don't populate password for security
                    document.getElementById('smtpFromEmail').value = s.smtp_from_email || '';
                    document.getElementById('smtpFromName').value = s.smtp_from_name || '';
                    toggleSmtpAuth();

                    // Set mailbox
                    if (s.mailbox_id) {
                        document.getElementById('selectedMailbox').value = s.mailbox_id;
                    }
                }
            } catch (error) {
                console.error('Error loading settings:', error);
            }
        }

        document.getElementById('emailSettingsForm').addEventListener('submit', async function(e) {
            e.preventDefault();

            const settings = {
                email_method: document.querySelector('input[name="email_method"]:checked').value,
                smtp_host: document.getElementById('smtpHost').value,
                smtp_port: document.getElementById('smtpPort').value,
                smtp_encryption: document.getElementById('smtpEncryption').value,
                smtp_auth: document.getElementById('smtpAuth').value,
                smtp_username: document.getElementById('smtpUsername').value,
                smtp_password: document.getElementById('smtpPassword').value,
                smtp_from_email: document.getElementById('smtpFromEmail').value,
                smtp_from_name: document.getElementById('smtpFromName').value,
                mailbox_id: document.getElementById('selectedMailbox').value
            };

            try {
                const response = await fetch(API_BASE + 'save_email_settings.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ settings })
                });
                const data = await response.json();

                if (data.success) {
                    showToast(window.t('knowledge.settings.toast_settings_saved'), 'success');
                } else {
                    showToast(window.t('knowledge.settings.toast_error', { message: data.error }), 'error');
                }
            } catch (error) {
                console.error('Error saving settings:', error);
                showToast(window.t('knowledge.settings.toast_save_failed'), 'error');
            }
        });

        async function testSmtp() {
            const resultDiv = document.getElementById('smtpTestResult');
            resultDiv.className = 'test-result';
            resultDiv.style.display = 'block';
            resultDiv.textContent = window.t('knowledge.settings.test_connecting');

            const settings = {
                smtp_host: document.getElementById('smtpHost').value,
                smtp_port: document.getElementById('smtpPort').value,
                smtp_encryption: document.getElementById('smtpEncryption').value,
                smtp_auth: document.getElementById('smtpAuth').value,
                smtp_username: document.getElementById('smtpUsername').value,
                smtp_password: document.getElementById('smtpPassword').value
            };

            try {
                const response = await fetch(API_BASE + 'test_smtp.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(settings)
                });
                const data = await response.json();

                if (data.success) {
                    resultDiv.className = 'test-result success';
                    resultDiv.textContent = window.t('knowledge.settings.test_smtp_ok');
                } else {
                    resultDiv.className = 'test-result error';
                    resultDiv.textContent = window.t('knowledge.settings.test_smtp_failed', { message: data.error });
                }
            } catch (error) {
                resultDiv.className = 'test-result error';
                resultDiv.textContent = window.t('knowledge.settings.test_error', { message: error.message });
            }
        }

        // === AI Settings ===

        // Embedding settings, embedding stats and recycle bin settings on page load.
        // (The OpenAI key form that sat on the AI tab is the Embeddings tab's now - GH #449.)
        // TRAP: deferred - embLoad() reads EMB_API, a const declared further down this
        // script; called now it would hit the const before its line ran and fail silently.
        if (document.getElementById('embProvider')) setTimeout(embLoad, 0);
        loadEmbeddingStats();
        loadRecycleBinSettings();

        /* The assistant's tunables. Values are clamped server-side too — the
           number inputs' min/max are a convenience, not the guard. */
        // GH #525: the rules the Knowledge AI must follow.
        (function initAiRules() {
            const form = document.getElementById('aiRulesForm');
            if (!form) return;
            const box = document.getElementById('aiRules');
            fetch(API_BASE + 'ai_rules.php').then(r => r.json()).then(d => { if (d.success) box.value = d.rules || ''; }).catch(() => {});
            form.addEventListener('submit', async function (e) {
                e.preventDefault();
                try {
                    const d = await (await fetch(API_BASE + 'ai_rules.php', { method: 'POST', headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ rules: box.value }) })).json();
                    if (!d.success) { showToast(d.error || window.t('knowledge.assistant_ui.save_failed'), 'error'); return; }
                    box.value = d.rules || '';
                    showToast(<?php echo json_encode(t('knowledge.settings.ai_rules_saved')); ?>, 'success');
                } catch (err) { showToast(window.t('knowledge.assistant_ui.save_failed'), 'error'); }
            });
        })();

        // #605 follow-up: picture descriptions - how many are done, and the Describe button.
        (function initPictureDescriptions() {
            const box = document.getElementById('picDescBox');
            if (!box) return;
            const statusEl = document.getElementById('picDescStatus');
            const errorEl = document.getElementById('picDescError');
            const btn = document.getElementById('picDescBtn');
            const T = <?php echo json_encode([
                'none'     => t('knowledge.settings.pic_desc_none'),
                'off'      => t('knowledge.settings.pic_desc_off'),
                'counts'   => t('knowledge.settings.pic_desc_counts'),
                'working'  => t('knowledge.settings.pic_desc_working'),
                'last'     => t('knowledge.settings.pic_desc_last_error'),
                'verify'   => t('knowledge.settings.pic_desc_verify'),
                'failed'   => t('knowledge.settings.pic_desc_request_failed'),
            ]); ?>;
            const fill = (s, v) => s.replace(/\{(\w+)\}/g, (m, k) => v[k] !== undefined ? v[k] : m);
            function show(s) {
                if (!s.ready) { statusEl.textContent = T.verify; btn.disabled = true; return; }
                statusEl.textContent = !s.configured ? T.off : (s.total === 0 ? T.none : fill(T.counts, s));
                btn.disabled = !s.configured || (s.waiting === 0 && s.failed === 0);
                errorEl.style.display = s.last_error ? '' : 'none';
                errorEl.textContent = s.last_error ? fill(T.last, { error: s.last_error }) : '';
            }
            async function load() {
                try { const d = await (await fetch(API_BASE + 'picture_descriptions.php')).json(); if (d.success) show(d.status); }
                catch (e) { /* the panel still works; the count just stays blank */ }
            }
            btn.addEventListener('click', async function () {
                btn.disabled = true;
                let retry = true;
                // A few pictures per request, so the count moves and no request runs long.
                for (let i = 0; i < 200; i++) {
                    statusEl.textContent = T.working;
                    let d;
                    try {
                        d = await (await fetch(API_BASE + 'picture_descriptions.php', { method: 'POST', headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({ action: 'describe', retry: retry }) })).json();
                    } catch (e) { d = null; }
                    retry = false;
                    if (!d || !d.success) { showToast((d && d.error) || T.failed, 'error'); break; }
                    show(d.status);
                    if (d.status.waiting === 0 || (d.result.described + d.result.failed) === 0) break;
                }
                load();
            });
            // The panel's own Save sets the model up: look again once it has.
            document.addEventListener('ai-settings-saved', load);
            load();
        })();

        (function initAssistantSettings() {
            const form = document.getElementById('assistantSettingsForm');
            if (!form) return;

            const fields = {
                gapMinCluster:       'knowledge_gap_min_cluster',
                gapLookback:         'knowledge_gap_lookback_days',
                gapArticleThreshold: 'knowledge_gap_article_threshold',
                gapClusterThreshold: 'knowledge_gap_cluster_threshold',
                chatLearn:           'knowledge_chat_learn',
                chatLearnAnswered:   'knowledge_chat_learn_answered'
            };

            fetch(API_BASE + 'assistant_settings.php')
                .then(r => r.json())
                .then(d => {
                    if (!d.success) return;
                    Object.entries(fields).forEach(([id, key]) => {
                        const el = document.getElementById(id);
                        if (el && d.settings[key] !== undefined) el.value = d.settings[key];
                    });
                })
                .catch(() => { /* defaults still apply server-side */ });

            form.addEventListener('submit', async function(e) {
                e.preventDefault();
                const payload = {};
                Object.entries(fields).forEach(([id, key]) => {
                    const el = document.getElementById(id);
                    if (el && el.value !== '') payload[key] = el.value;
                });
                try {
                    const res = await fetch(API_BASE + 'assistant_settings.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify(payload)
                    });
                    const data = await res.json();
                    if (data.success) {
                        // Reflect what the server actually stored — a value it
                        // clamped must not keep showing the number you typed.
                        Object.entries(fields).forEach(([id, key]) => {
                            const el = document.getElementById(id);
                            if (el && data.saved[key] !== undefined) el.value = data.saved[key];
                        });
                        showToast(window.t('common.saved'), 'success');
                    } else {
                        showToast(data.error || window.t('knowledge.assistant_ui.save_failed'), 'error');
                    }
                } catch (err) {
                    showToast(window.t('knowledge.assistant_ui.save_failed'), 'error');
                }
            });
        })();

        // === Embedding settings (GH #449): api/knowledge/embedding_settings.php ===
        const EMB_API = API_BASE + 'embedding_settings.php';
        let embState = {};
        const embEl = id => document.getElementById(id);

        function embSyncProvider() {
            const p = embEl('embProvider').value;
            document.querySelectorAll('.emb-azure').forEach(e => e.style.display = p === 'azure' ? '' : 'none');
            document.querySelectorAll('.emb-compat').forEach(e => e.style.display = p === 'openai_compatible' ? '' : 'none');
            embEl('embKeyLabel').textContent = window.t(p === 'openai_compatible' ? 'knowledge.settings.emb_key_optional' : 'knowledge.settings.emb_key');
            embEl('embModelLabel').textContent = window.t(p === 'azure' ? 'knowledge.settings.emb_azure_model' : 'knowledge.settings.emb_model');
            const saved = embState.has_key && p === embState.provider;
            embEl('embKeyHint').textContent = saved ? window.t('knowledge.settings.emb_key_saved', { hint: embState.key_hint }) : '';
            embEl('embClearWrap').style.display = saved ? '' : 'none';
            embEl('embModelHint').style.display = p === 'openai_compatible' ? '' : 'none';
        }
        // The posted fields. The key box is EMPTY unless a new key is typed - blank keeps the saved one.
        function embFields() {
            return { provider: embEl('embProvider').value, model: embEl('embModel').value, api_key: embEl('embKey').value,
                     clear_api_key: embEl('embClearKey').checked,
                     azure_endpoint: embEl('embAzEndpoint').value, azure_deployment: embEl('embAzDeployment').value,
                     azure_api_version: embEl('embAzVersion').value, compatible_base_url: embEl('embBaseUrl').value };
        }
        function embMsg(text, cls) { const m = embEl('embMsg'); m.textContent = text || ''; m.className = 'emb-msg' + (cls ? ' ' + cls : ''); }
        function embFillModels(models, keep) {
            const sel = embEl('embModel');
            sel.textContent = '';
            const list = models.slice();
            if (keep && !list.includes(keep)) list.unshift(keep);
            list.forEach(m => { const o = document.createElement('option'); o.value = m; o.textContent = m; sel.appendChild(o); });
            if (keep) sel.value = keep;
        }
        async function embPost(body) {
            const r = await fetch(EMB_API, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
            const d = await r.json();
            if (!d.success && d.error && body.action !== 'test') throw new Error(d.error);
            return d;
        }
        async function embLoadModels() {
            const keep = embEl('embModel').value || embState.model;
            try {
                const d = await embPost(Object.assign({ action: 'models' }, embFields()));
                embFillModels(d.models || [], keep);
                embMsg(d.error ? window.t('knowledge.settings.emb_models_failed', { message: d.error }) : '', d.error ? 'bad' : '');
            } catch (e) { embMsg(e.message, 'bad'); }
        }
        function embApply(d) {
            embState = d;
            embEl('embProvider').value = d.provider || 'openai';
            embEl('embAzEndpoint').value = d.azure_endpoint || '';
            embEl('embAzDeployment').value = d.azure_deployment || '';
            embEl('embAzVersion').value = d.azure_api_version || '';
            embEl('embBaseUrl').value = d.compatible_base_url || '';
            embEl('embKey').value = '';
            embEl('embClearKey').checked = false;
            embFillModels(d.model ? [d.model] : [], d.model);
            embSyncProvider();
        }
        async function embLoad() {
            try {
                const d = await fetch(EMB_API).then(r => r.json());
                if (d.success) { embApply(d); embLoadModels(); }
            } catch (e) { /* the stats line says what it can */ }
        }
        async function embSave() {
            const btn = embEl('embSave');
            btn.disabled = true;
            try {
                const d = await embPost(Object.assign({ action: 'save' }, embFields()));
                embApply(d);
                embMsg(window.t(d.model_changed ? 'knowledge.settings.emb_saved_changed' : 'knowledge.settings.emb_saved'), 'ok');
                loadEmbeddingStats();
            } catch (e) { embMsg(e.message, 'bad'); }
            finally { btn.disabled = false; }
        }
        async function embTest() {
            embMsg(window.t('knowledge.settings.emb_testing'));
            try {
                const d = await embPost({ action: 'test' });
                if (d.success) embMsg(window.t('knowledge.settings.emb_test_ok', { model: d.model, dims: d.dimensions, ms: d.ms }), 'ok');
                else embMsg(d.error, 'bad');
            } catch (e) { embMsg(e.message, 'bad'); }
        }

        // === Embedding Functions ===

        async function loadEmbeddingStats() {
            try {
                const response = await fetch(API_BASE + 'get_embedding_stats.php');
                const data = await response.json();

                const statsDiv = document.getElementById('embeddingStats');
                if (data.success) {
                    const { total, with_embeddings, without_embeddings } = data.stats;
                    if (total === 0) {
                        statsDiv.textContent = window.t('knowledge.settings.embed_none');
                    } else if (without_embeddings === 0) {
                        statsDiv.innerHTML = `<span style="color: var(--success-text, #155724);">${window.t('knowledge.settings.embed_all', { total: total })}</span>`;
                    } else {
                        statsDiv.innerHTML = window.t('knowledge.settings.embed_partial', { with: with_embeddings, total: total, missing: without_embeddings });
                    }
                    // GH #449: vectors from an older model no longer count - say so, rather than "missing".
                    if (data.stats.other_model > 0) {
                        const o = document.createElement('div');
                        o.textContent = window.t('knowledge.settings.embed_other_model', { n: data.stats.other_model, model: data.model });
                        statsDiv.appendChild(o);
                    }
                    // GH #449: Generate is only offered when it can work, and says why not.
                    const btn = document.getElementById('generateEmbeddingsBtn');
                    const blocked = document.getElementById('embeddingBlocked');
                    btn.disabled = !data.usable;
                    btn.title = data.usable ? '' : (data.reason || '');
                    blocked.textContent = data.usable ? '' : (data.reason || '');
                    blocked.style.display = data.usable ? 'none' : '';
                } else {
                    statsDiv.textContent = window.t('knowledge.settings.embed_error', { message: data.error });
                }
            } catch (error) {
                document.getElementById('embeddingStats').textContent = window.t('knowledge.settings.embed_error_short');
            }
        }

        async function generateEmbeddings() {
            const btn = document.getElementById('generateEmbeddingsBtn');
            const progressDiv = document.getElementById('embeddingProgress');
            const progressBar = document.getElementById('embeddingProgressBar');
            const progressText = document.getElementById('embeddingProgressText');
            const resultDiv = document.getElementById('embeddingResult');

            btn.disabled = true;
            btn.textContent = window.t('knowledge.settings.embed_generating');
            progressDiv.style.display = 'block';
            resultDiv.className = 'test-result';
            resultDiv.textContent = '';   // hidden by the bare 'test-result' class above. TRAP: never an inline display:none here - it outranked the success / error class, so no result was ever shown (GH #449)

            try {
                // Get list of articles needing embeddings
                const listResponse = await fetch(API_BASE + 'get_articles_for_embedding.php');
                const listData = await listResponse.json();

                if (!listData.success) {
                    throw new Error(listData.error || window.t('knowledge.settings.embed_get_failed'));
                }

                const articles = listData.articles;
                if (articles.length === 0) {
                    progressDiv.style.display = 'none';
                    resultDiv.className = 'test-result success';
                    resultDiv.textContent = window.t('knowledge.settings.embed_all_done');
                    btn.disabled = false;
                    btn.textContent = window.t('knowledge.settings.generate');
                    return;
                }

                let processed = 0;
                let errors = 0;
                // GH #449: the reasons, counted, on the page - not only in the console.
                const reasons = new Map();
                let stoppedBy = null;

                for (const article of articles) {
                    progressText.textContent = window.t('knowledge.settings.embed_processing', { title: article.title, current: processed + 1, total: articles.length });
                    progressBar.style.width = ((processed / articles.length) * 100) + '%';

                    try {
                        const response = await fetch(API_BASE + 'generate_embedding.php', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({ article_id: article.id })
                        });
                        const data = await response.json();

                        if (!data.success) {
                            errors++;
                            const why = data.error || window.t('knowledge.settings.embed_unknown_error');
                            reasons.set(why, (reasons.get(why) || 0) + 1);
                            // The setup's fault (no key, key refused, no connection, unknown model,
                            // quota): every next article would fail the same way. Stop here.
                            if (data.fatal) { processed++; stoppedBy = why; break; }
                        }
                    } catch (err) {
                        errors++;
                        reasons.set(err.message, (reasons.get(err.message) || 0) + 1);
                    }

                    processed++;
                }

                progressBar.style.width = '100%';
                progressDiv.style.display = 'none';

                if (errors === 0) {
                    resultDiv.className = 'test-result success';
                    resultDiv.textContent = window.t('knowledge.settings.embed_success', { count: processed });
                } else {
                    resultDiv.className = 'test-result error';
                    resultDiv.textContent = stoppedBy !== null
                        ? window.t('knowledge.settings.embed_stopped', { done: processed - errors, total: articles.length })
                        : window.t('knowledge.settings.embed_errors', { errors: errors, total: processed });
                    const ul = document.createElement('ul');
                    ul.className = 'emb-errors';
                    reasons.forEach((n, why) => {
                        const li = document.createElement('li');
                        li.textContent = n > 1 ? window.t('knowledge.settings.embed_reason_count', { reason: why, n: n }) : why;
                        ul.appendChild(li);
                    });
                    resultDiv.appendChild(ul);
                }

                loadEmbeddingStats();

            } catch (error) {
                progressDiv.style.display = 'none';
                resultDiv.className = 'test-result error';
                resultDiv.textContent = window.t('knowledge.settings.toast_error', { message: error.message });
            }

            btn.disabled = false;
            btn.textContent = window.t('knowledge.settings.generate');
        }

        // === Images uploaded through the API (GH #417) ===
        (function () {
            const sel = document.getElementById('kbImageMaxMb');
            const box = document.getElementById('kbImagesServer');
            const form = document.getElementById('kbImagesForm');
            if (!sel || !box || !form) return;
            /** A byte count as "13.5 MB" in the page's language. */
            const size = function (b) { return window.t('knowledge.settings.images_size', { n: Math.ceil(b / 104857.6) / 10 }); };
            /** Says whether PHP here can take an image of the chosen size, and what to raise if not. */
            function check() {
                const f = (window.KB_IMAGE_FIT || {})[sel.value];
                box.textContent = '';
                if (!f) return;
                const lines = [];
                if (f.request_max !== null && f.request_max < f.request_needed) lines.push(window.t('knowledge.settings.images_server_request', { have: size(f.request_max), need: size(f.request_needed) }));
                if (f.memory_max !== null && f.memory_max < f.memory_needed) lines.push(window.t('knowledge.settings.images_server_memory', { have: size(f.memory_max), need: size(f.memory_needed) }));
                if (!lines.length) lines.push(window.t('knowledge.settings.images_server_ok'));
                box.className = 'test-result ' + (f.within ? 'success' : 'error');
                box.style.display = 'block';
                box.style.marginBottom = '16px';
                lines.forEach(function (l) { const d = document.createElement('div'); d.textContent = l; box.appendChild(d); });
            }
            sel.addEventListener('change', check);
            check();
            form.addEventListener('submit', async function (e) {
                e.preventDefault();
                try {
                    const response = await fetch(API_BASE + 'save_email_settings.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ settings: { image_max_mb: parseInt(sel.value, 10) } })
                    });
                    const data = await response.json();
                    if (data.success) showToast(window.t('knowledge.settings.toast_settings_saved'), 'success');
                    else showToast(window.t('knowledge.settings.toast_error', { message: data.error }), 'error');
                } catch (error) {
                    showToast(window.t('knowledge.settings.toast_save_failed'), 'error');
                }
            });
        })();

        // === Review reminders (GH #469) ===
        (function () {
            const form = document.getElementById('kbReviewsForm');
            if (!form) return;
            form.addEventListener('submit', async function (e) {
                e.preventDefault();
                try {
                    const response = await fetch('../../api/settings/save_system_settings.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ settings: {
                            knowledge_review_reminders:  document.getElementById('kbReviewMode').value,
                            knowledge_review_warn_days:  document.getElementById('kbReviewWarn').value,
                            knowledge_review_unowned_to: document.getElementById('kbReviewUnowned').value
                        } })
                    });
                    const data = await response.json();
                    if (data.success) showToast(window.t('knowledge.settings.toast_settings_saved'), 'success');
                    else showToast(window.t('knowledge.settings.toast_error', { message: data.error }), 'error');
                } catch (error) {
                    showToast(window.t('knowledge.settings.toast_save_failed'), 'error');
                }
            });
        })();

        // GH #465: whether every save keeps a version.
        (function () {
            const form = document.getElementById('kbVersionsForm');
            if (!form) return;
            form.addEventListener('submit', async function (e) {
                e.preventDefault();
                try {
                    const response = await fetch('../../api/settings/save_system_settings.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ settings: { knowledge_auto_version: document.getElementById('kbAutoVersion').value } })
                    });
                    const data = await response.json();
                    if (data.success) showToast(window.t('knowledge.settings.toast_settings_saved'), 'success');
                    else showToast(window.t('knowledge.settings.toast_error', { message: data.error }), 'error');
                } catch (error) {
                    showToast(window.t('knowledge.settings.toast_save_failed'), 'error');
                }
            });
        })();

        // GH #481: who article cards and rows name.
        (function () {
            const form = document.getElementById('kbDisplayForm');
            if (!form) return;
            form.addEventListener('submit', async function (e) {
                e.preventDefault();
                try {
                    const response = await fetch('../../api/settings/save_system_settings.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ settings: { knowledge_list_person: document.getElementById('kbListPerson').value } })
                    });
                    const data = await response.json();
                    if (data.success) showToast(window.t('knowledge.settings.toast_settings_saved'), 'success');
                    else showToast(window.t('knowledge.settings.toast_error', { message: data.error }), 'error');
                } catch (error) {
                    showToast(window.t('knowledge.settings.toast_save_failed'), 'error');
                }
            });
        })();

        // === Recycle Bin Settings ===

        async function loadRecycleBinSettings() {
            try {
                const response = await fetch(API_BASE + 'get_email_settings.php');
                const data = await response.json();
                if (data.success && data.settings) {
                    const days = data.settings.recycle_bin_days ?? 30;
                    document.getElementById('recycleBinDays').value = days;
                }
            } catch (error) {
                console.error('Error loading recycle bin settings:', error);
            }
        }

        document.getElementById('recycleBinSettingsForm').addEventListener('submit', async function(e) {
            e.preventDefault();

            const parsed = parseInt(document.getElementById('recycleBinDays').value, 10);
            const days = Math.max(0, Math.min(999, isNaN(parsed) ? 30 : parsed));
            document.getElementById('recycleBinDays').value = days;

            try {
                const response = await fetch(API_BASE + 'save_email_settings.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ settings: { recycle_bin_days: days } })
                });
                const data = await response.json();

                if (data.success) {
                    showToast(window.t('knowledge.settings.toast_settings_saved'), 'success');
                } else {
                    showToast(window.t('knowledge.settings.toast_error', { message: data.error }), 'error');
                }
            } catch (error) {
                console.error('Error saving recycle bin settings:', error);
                showToast(window.t('knowledge.settings.toast_save_failed'), 'error');
            }
        });
    </script>
    <script src="../../assets/js/mobile.js?v=101"></script>
</body>
</html>
