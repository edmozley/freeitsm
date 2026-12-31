<?php
/**
 * Tickets Module Help Guide - Full page with left pane navigation
 */
session_start();
require_once '../config.php';
require_once '../includes/i18n.php';
require_once '../includes/functions.php';
require_once '../includes/tenancy.php';
require_once '../includes/theme.php';
I18n::initFromSession();

if (!isset($_SESSION['analyst_id'])) {
    header('Location: ../auth/login.php');
    exit;
}
requireModuleAccess('tickets');

$current_page = 'help';
$path_prefix = '../';
$translationNamespaces = ['common', 'tickets'];

// The companies / email-routing section only makes sense once the install serves
// more than one company — keep it invisible on a single-company install, exactly
// like the rest of multi-tenancy (isMultiTenant gate).
$showTenancyHelp = false;
try {
    $conn = connectToDatabase();
    $showTenancyHelp = isMultiTenant($conn);
} catch (Exception $e) {
    $showTenancyHelp = false;
}
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('tickets', t('tickets.nav.help'))); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/help.css?v=6">
    <style>
        /* Tickets is the one module with no accent of its own — it uses the
           application's brand colour, which help.css already reads from
           --accent. */

        /* #659 follow-up: how a person gets from the directory to a form, drawn as
           five steps (an ordered list, so it reads in order without the picture),
           and the "why isn't someone there" table under it. */
        .dirg-flow { list-style: none; margin: var(--space-3, 12px) 0; padding: 0; display: flex; flex-wrap: wrap; gap: var(--space-5, 20px); align-items: stretch; }
        .dirg-flow li { position: relative; flex: 1 1 150px; padding: var(--space-3, 12px); border: thin solid var(--border, #e0e0e0); border-radius: var(--radius-lg, 8px); background: var(--surface-3, #f8f9fa); font-size: var(--font-size-md, 13px); }
        .dirg-flow li > strong:first-child { display: block; margin-bottom: var(--space-1, 4px); color: var(--accent); }   /* the step title only - not a bold word in its text */
        .dirg-flow li .dirg-n { display: inline-flex; align-items: center; justify-content: center; width: 1.6em; height: 1.6em; margin-right: var(--space-1, 4px); border-radius: var(--radius-pill, 999px); background: var(--accent); color: var(--on-accent); font-size: var(--font-size-sm, 12px); }
        .dirg-flow li:not(:last-child)::after { content: '\2192'; position: absolute; right: calc(-1 * var(--space-5, 20px)); top: 50%; width: var(--space-5, 20px); text-align: center; transform: translateY(-50%); color: var(--text-muted, #666); font-size: var(--font-size-lg, 14px); }
        .dirg-flow li.dirg-copy { border-color: var(--accent); }
        .dirg-flow .dirg-copy-note { display: block; margin-top: var(--space-2, 8px); color: var(--accent); font-size: var(--font-size-sm, 12px); }
        .dirg-why { width: 100%; border-collapse: collapse; margin: var(--space-3, 12px) 0; font-size: var(--font-size-md, 13px); }
        .dirg-why th, .dirg-why td { text-align: left; vertical-align: top; padding: var(--space-2, 8px); border-bottom: thin solid var(--border, #e0e0e0); }
        .dirg-why th { color: var(--text-muted, #666); font-weight: 600; }
        @media (max-width: 768px) {
            .dirg-flow { flex-direction: column; gap: var(--space-4, 16px); }
            .dirg-flow li { flex: 0 0 auto; }   /* the 150px basis would become a height in a column */
            .dirg-flow li:not(:last-child)::after { content: '\2193'; right: auto; left: 50%; top: auto; bottom: calc(-1 * var(--space-4, 16px)); transform: translateX(-50%); }
            .dirg-why thead { display: none; }
            .dirg-why tr { display: block; padding: var(--space-2, 8px) 0; border-bottom: thin solid var(--border, #e0e0e0); }
            .dirg-why td { display: block; border: 0; padding: var(--space-1, 4px) 0; }
        }
    </style>
    <link rel="stylesheet" href="../assets/css/mobile.css?v=222">
</head>
<body data-mobile-page="tickets-help">
    <?php include 'includes/header.php'; ?>

    <div class="help-container">
        <!-- Left pane navigation -->
        <div class="help-sidebar">
            <h3><?php echo htmlspecialchars(t('tickets.help.sidebar_title')); ?></h3>
            <a href="#overview" class="help-nav-link active" data-section="overview">
                <span class="help-nav-num">1</span>
                <?php echo t('tickets.help.nav.overview'); ?>
            </a>
            <a href="#inbox" class="help-nav-link" data-section="inbox">
                <span class="help-nav-num">2</span>
                <?php echo t('tickets.help.nav.inbox'); ?>
            </a>
            <a href="#working-with-tickets" class="help-nav-link" data-section="working-with-tickets">
                <span class="help-nav-num">3</span>
                <?php echo t('tickets.help.nav.working_with_tickets'); ?>
            </a>
            <a href="#working-faster" class="help-nav-link" data-section="working-faster">
                <span class="help-nav-num">4</span>
                <?php echo t('tickets.help.nav.working_faster'); ?>
            </a>
            <a href="#comments-attachments" class="help-nav-link" data-section="comments-attachments">
                <span class="help-nav-num">5</span>
                <?php echo t('tickets.help.nav.comments_attachments'); ?>
            </a>
            <a href="#ai-tools" class="help-nav-link" data-section="ai-tools">
                <span class="help-nav-num">6</span>
                <?php echo t('tickets.help.nav.ai_tools'); ?>
            </a>
            <a href="#csat" class="help-nav-link" data-section="csat">
                <span class="help-nav-num">7</span>
                <?php echo t('tickets.help.nav.csat'); ?>
            </a>
            <a href="#user-management" class="help-nav-link" data-section="user-management">
                <span class="help-nav-num">8</span>
                <?php echo t('tickets.help.nav.user_management'); ?>
            </a>
            <a href="#dashboard" class="help-nav-link" data-section="dashboard">
                <span class="help-nav-num">9</span>
                <?php echo t('tickets.help.nav.dashboard'); ?>
            </a>
            <a href="#calendar-rota" class="help-nav-link" data-section="calendar-rota">
                <span class="help-nav-num">10</span>
                <?php echo t('tickets.help.nav.calendar_rota'); ?>
            </a>
            <a href="#settings" class="help-nav-link" data-section="settings">
                <span class="help-nav-num">11</span>
                <?php echo t('tickets.help.nav.settings'); ?>
            </a>
            <a href="#tips" class="help-nav-link" data-section="tips">
                <span class="help-nav-num">12</span>
                <?php echo t('tickets.help.nav.tips'); ?>
            </a>
            <?php if ($showTenancyHelp): ?>
            <a href="#companies" class="help-nav-link" data-section="companies">
                <span class="help-nav-num">13</span>
                <?php echo t('tickets.help.nav.companies'); ?>
            </a>
            <?php endif; ?>
            <a href="#whatsapp" class="help-nav-link" data-section="whatsapp">
                <span class="help-nav-num"><?php echo $showTenancyHelp ? 14 : 13; ?></span>
                WhatsApp &amp; Telegram
            </a>
            <a href="#confidential" class="help-nav-link" data-section="confidential">
                <span class="help-nav-num"><?php echo $showTenancyHelp ? 15 : 14; ?></span>
                Confidential tickets
            </a>
            <a href="#case-reports" class="help-nav-link" data-section="case-reports">
                <span class="help-nav-num"><?php echo $showTenancyHelp ? 16 : 15; ?></span>
                <?php echo htmlspecialchars(t('tickets.help.case.nav')); ?>
            </a>
            <a href="#workspace" class="help-nav-link" data-section="workspace">
                <span class="help-nav-num"><?php echo $showTenancyHelp ? 17 : 16; ?></span>
                <?php echo htmlspecialchars(t('tickets.help.workspace.nav')); ?>
            </a>
        </div>

        <!-- Main content area -->
        <div class="help-main" id="helpMain">
            <!-- Hero banner -->
            <div class="help-hero">
                <h2><?php echo t('tickets.help.hero_title'); ?></h2>
                <p><?php echo t('tickets.help.hero_sub'); ?></p>
            </div>

            <div class="help-content">

                <!-- Section 1: Overview -->
                <div class="help-section" id="overview">
                    <div class="help-section-header">
                        <span class="help-section-num">1</span>
                        <div>
                            <h3><?php echo t('tickets.help.overview.heading'); ?></h3>
                            <p><?php echo t('tickets.help.overview.intro'); ?></p>
                        </div>
                    </div>
                    <div class="help-cards">
                        <div class="help-card">
                            <div class="help-card-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="22 12 16 12 14 15 10 15 8 12 2 12"></polyline><path d="M5.45 5.11L2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"></path></svg>
                            </div>
                            <h4><?php echo t('tickets.help.overview.card_inbox_title'); ?></h4>
                            <p><?php echo t('tickets.help.overview.card_inbox_body'); ?></p>
                        </div>
                        <div class="help-card">
                            <div class="help-card-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7"></rect><rect x="14" y="3" width="7" height="7"></rect><rect x="14" y="14" width="7" height="7"></rect><rect x="3" y="14" width="7" height="7"></rect></svg>
                            </div>
                            <h4><?php echo t('tickets.help.overview.card_dashboard_title'); ?></h4>
                            <p><?php echo t('tickets.help.overview.card_dashboard_body'); ?></p>
                        </div>
                        <div class="help-card">
                            <div class="help-card-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
                            </div>
                            <h4><?php echo t('tickets.help.overview.card_calendar_title'); ?></h4>
                            <p><?php echo t('tickets.help.overview.card_calendar_body'); ?></p>
                        </div>
                        <div class="help-card">
                            <div class="help-card-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
                            </div>
                            <h4><?php echo t('tickets.help.overview.card_rota_title'); ?></h4>
                            <p><?php echo t('tickets.help.overview.card_rota_body'); ?></p>
                        </div>
                    </div>
                </div>

                <!-- Section 2: The Inbox -->
                <div class="help-section" id="inbox">
                    <div class="help-section-header">
                        <span class="help-section-num">2</span>
                        <div>
                            <h3><?php echo t('tickets.help.inbox.heading'); ?></h3>
                            <p><?php echo t('tickets.help.inbox.intro'); ?></p>
                        </div>
                    </div>
                    <p><?php echo t('tickets.help.inbox.p_live'); ?></p>
                    <p><?php echo t('tickets.help.inbox.p_folders'); ?></p>
                    <div class="help-list">
                        <div><?php echo t('tickets.help.inbox.field_my'); ?></div>
                        <div><?php echo t('tickets.help.inbox.field_unassigned'); ?></div>
                        <div><?php echo t('tickets.help.inbox.field_all_open'); ?></div>
                        <div><?php echo t('tickets.help.inbox.field_closed'); ?></div>
                        <div><?php echo t('tickets.help.inbox.field_dept'); ?></div>
                    </div>

                    <p style="margin-top: var(--space-5, 20px);"><?php echo t('tickets.help.inbox.switch_heading'); ?></p>
                    <p><?php echo t('tickets.help.inbox.switch_body'); ?></p>
                    <!-- Discussion #292: hiding the folder panel. -->
                    <p><?php echo t('tickets.help.inbox.folders_hide'); ?></p>
                    <p><?php echo t('tickets.help.inbox.folders_narrow'); ?></p>   <!-- GH #413 -->
                    <p><?php echo t('tickets.help.inbox.folders_access'); ?></p>   <!-- GH #497 -->

                    <p><?php echo t('tickets.help.inbox.p_actions'); ?></p>
                    <p><?php echo t('tickets.help.inbox.filter_body'); ?></p>
                    <!-- What the name on a row means, and where to change it (#143). -->
                    <p><?php echo t('tickets.help.inbox.row_name'); ?></p>
                    <p class="help-note"><?php echo t('tickets.help.inbox.tip'); ?></p>
                </div>

                <!-- Section 3: Working with Tickets (highlighted) -->
                <div class="help-section" id="working-with-tickets">
                    <div class="help-section-header">
                        <span class="help-section-num">3</span>
                        <h3><?php echo t('tickets.help.working.heading'); ?></h3>
                    </div>
                    <p><?php echo t('tickets.help.working.intro'); ?></p>

                    <p><?php echo t('tickets.help.working.creating_heading'); ?></p>
                    <div class="help-steps">
                        <div class="help-step">
                            <div class="help-step-num">1</div>
                            <div>
                                <?php echo t('tickets.help.working.step1'); ?>
                            </div>
                        </div>
                        <div class="help-step">
                            <div class="help-step-num">2</div>
                            <div>
                                <?php echo t('tickets.help.working.step2'); ?>
                            </div>
                        </div>
                        <div class="help-step">
                            <div class="help-step-num">3</div>
                            <div>
                                <?php echo t('tickets.help.working.step3'); ?>
                            </div>
                        </div>
                        <div class="help-step">
                            <div class="help-step-num">4</div>
                            <div>
                                <?php echo t('tickets.help.working.step4'); ?>
                            </div>
                        </div>
                        <div class="help-step">
                            <div class="help-step-num">5</div>
                            <div>
                                <?php echo t('tickets.help.working.step5'); ?>
                            </div>
                        </div>
                    </div>

                    <p style="margin-top: var(--space-5, 20px);"><?php echo t('tickets.help.working.editing_heading'); ?></p>
                    <p><?php echo t('tickets.help.working.editing_body'); ?></p>
                    <div class="help-cards cols-3">
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.working.card_status_title'); ?></strong>
                            <span><?php echo t('tickets.help.working.card_status_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.working.card_priority_title'); ?></strong>
                            <span><?php echo t('tickets.help.working.card_priority_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.working.card_category_title'); ?></strong>
                            <span><?php echo t('tickets.help.working.card_category_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.working.card_analyst_title'); ?></strong>
                            <span><?php echo t('tickets.help.working.card_analyst_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.working.card_enduser_title'); ?></strong>
                            <span><?php echo t('tickets.help.working.card_enduser_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.working.card_dept_title'); ?></strong>
                            <span><?php echo t('tickets.help.working.card_dept_body'); ?></span>
                        </div>
                    </div>

                    <div class="help-flow">
                        <div class="help-flow-step"><?php echo t('tickets.help.working.flow_new'); ?></div>
                        <div class="help-flow-arrow">&rarr;</div>
                        <div class="help-flow-step"><?php echo t('tickets.help.working.flow_in_progress'); ?></div>
                        <div class="help-flow-arrow">&rarr;</div>
                        <div class="help-flow-step"><?php echo t('tickets.help.working.flow_resolved'); ?></div>
                        <div class="help-flow-arrow">&rarr;</div>
                        <div class="help-flow-step"><?php echo t('tickets.help.working.flow_closed'); ?></div>
                    </div>
                    <?php /* GH #596 */ ?>
                    <p style="margin-top: var(--space-4, 16px);"><?php echo t('tickets.help.working.close_button'); ?></p>

                    <p style="margin-top: var(--space-6, 24px);"><?php echo t('tickets.help.working.triage_heading'); ?></p>
                    <p><?php echo t('tickets.help.working.triage_body'); ?></p>
                    <div class="help-list">
                        <div><?php echo t('tickets.help.working.triage_dept'); ?></div>
                        <div><?php echo t('tickets.help.working.triage_analyst'); ?></div>
                        <div><?php echo t('tickets.help.working.triage_spring'); ?></div>
                    </div>

                    <p style="margin-top: var(--space-5, 20px);"><?php echo t('tickets.help.working.fullscreen_heading'); ?></p>
                    <p><?php echo t('tickets.help.working.fullscreen_body'); ?></p>
                    <div class="help-list">
                        <div><?php echo t('tickets.help.working.fullscreen_max'); ?></div>
                        <div><?php echo t('tickets.help.working.fullscreen_dbl'); ?></div>
                        <div><?php echo t('tickets.help.working.fullscreen_sticks'); ?></div>
                        <div><?php echo t('tickets.help.working.fullscreen_back'); ?></div>
                        <div><?php echo t('tickets.help.working.fullscreen_keys'); ?></div>
                    </div>

                    <?php /* GH #226: pictures and PDFs open in the Files viewer, in a window over the ticket. */ ?>
                    <p style="margin-top: var(--space-5, 20px);"><?php echo t('tickets.help.working.viewer_heading'); ?></p>
                    <p><?php echo t('tickets.help.working.viewer_body'); ?></p>
                    <div class="help-list">
                        <div><?php echo t('tickets.help.working.viewer_window'); ?></div>
                        <div><?php echo t('tickets.help.working.viewer_close'); ?></div>
                        <div><?php echo t('tickets.help.working.viewer_other'); ?></div>
                    </div>

                    <?php /* GH #224: screenshots pasted into a note, in place. */ ?>
                    <p style="margin-top: var(--space-5, 20px);"><?php echo t('tickets.help.working.paste_heading'); ?></p>
                    <p><?php echo t('tickets.help.working.paste_body'); ?></p>
                    <div class="help-list">
                        <div><?php echo t('tickets.help.working.paste_shared'); ?></div>
                        <div><?php echo t('tickets.help.working.paste_save'); ?></div>
                        <div><?php echo t('tickets.help.working.paste_text'); ?></div>
                        <div><?php echo t('tickets.help.working.paste_edit'); ?></div>
                    </div>

                    <?php /* PR #670: code blocks in a note. */ ?>
                    <p style="margin-top: var(--space-5, 20px);"><?php echo t('tickets.help.working.code_heading'); ?></p>
                    <p><?php echo t('tickets.help.working.code_body'); ?></p>

                    <p style="margin-top: var(--space-5, 20px);"><?php echo t('tickets.help.working.rightclick_heading'); ?></p>
                    <p><?php echo t('tickets.help.working.rightclick_body'); ?></p>
                    <div class="help-list">
                        <div><?php echo t('tickets.help.working.rightclick_status'); ?></div>
                        <div><?php echo t('tickets.help.working.rightclick_priority'); ?></div>
                        <div><?php echo t('tickets.help.working.rightclick_assign'); ?></div>
                        <div><?php echo t('tickets.help.working.rightclick_cmdb'); ?></div>
                        <div><?php echo t('tickets.help.working.rightclick_time'); ?></div>
                        <div><?php echo t('tickets.help.working.rightclick_more'); ?></div>
                    </div>
                    <p><?php echo t('tickets.help.working.rightclick_phone'); ?></p>
                    <p class="help-note"><?php echo t('tickets.help.working.rightclick_tip'); ?></p>

                    <p style="margin-top: var(--space-5, 20px);"><?php echo t('tickets.help.working.time_heading'); ?></p>
                    <p><?php echo t('tickets.help.working.time_body'); ?></p>
                    <div class="help-steps">
                        <div class="help-step">
                            <div class="help-step-num">1</div>
                            <div>
                                <?php echo t('tickets.help.working.time_step1'); ?>
                            </div>
                        </div>
                        <div class="help-step">
                            <div class="help-step-num">2</div>
                            <div>
                                <?php echo t('tickets.help.working.time_step2'); ?>
                            </div>
                        </div>
                        <div class="help-step">
                            <div class="help-step-num">3</div>
                            <div>
                                <?php echo t('tickets.help.working.time_step3'); ?>
                            </div>
                        </div>
                    </div>
                    <p class="help-note"><?php echo t('tickets.help.working.time_tip1'); ?></p>

                    <p class="help-note"><?php echo t('tickets.help.working.time_tip2'); ?></p>

                    <h4><?php echo t('tickets.help_equipment.equipment_subheading_1'); ?></h4>

                    <p><?php echo t('tickets.help_equipment.equipment_p_1'); ?></p>

                    <p><?php echo t('tickets.help_equipment.equipment_p_2'); ?></p>

                    <p><?php echo t('tickets.help_equipment.equipment_p_3'); ?></p>

                    <p class="help-note"><?php echo t('tickets.help_equipment.equipment_p_4'); ?></p>

                    <?php /* GH #467: Knowledge articles in replies and notes, and on the ticket. */ ?>
                    <h4><?php echo htmlspecialchars(t('tickets.help.kb_articles.title')); ?></h4>
                    <p><?php echo t('tickets.help.kb_articles.reply'); ?></p>
                    <p><?php echo t('tickets.help.kb_articles.note'); ?></p>
                    <p><?php echo t('tickets.help.kb_articles.links'); ?></p>

                    <h4>Tasks that come out of a ticket</h4>

                    <p>Plenty of tickets lead to follow-up work &mdash; order the part, book the engineer, write it up afterwards. Choose <strong>Link to&hellip; &rarr; Task</strong> and that work becomes a task attached to the ticket, shown as a pill marked &#9744; while it is outstanding and &#9745; once it is done. A ticket can have as many tasks as it needs.</p>

                    <p><strong>The same box does both jobs.</strong> Type what the work is: as you type, FreeITSM searches the tasks you already have, and offers to <strong>create a task with exactly what you typed</strong> at the top of the list. So if the job is already on somebody's board you attach that one, and if it is not, you make it &mdash; without stopping to decide which of the two you are doing first. Seeing the near-matches as you type is the point: it is what stops a second copy of a task that already exists.</p>

                    <p>A task made this way <strong>belongs to you</strong> and starts on your own task list, because raising a task while working a ticket nearly always means you intend to do it. Reassign it from the task itself if it is really somebody else's. It also takes the ticket's company, so it appears alongside the rest of that client's work.</p>

                    <p>The pill shows the status, and a fraction such as <strong>2/5</strong> if the task has subtasks &mdash; so you can see how far along it is without opening it. Hover for who it is with. Click it to open the task in full.</p>

                    <p>You can attach a task <strong>without opening the ticket at all</strong>: right-click any ticket in the list and choose <strong>Link to task&hellip;</strong>.</p>

                    <p class="help-note warn"><strong>A task belongs to one ticket.</strong> If you attach a task that is already on another ticket, it <em>moves</em> &mdash; the other ticket loses it. FreeITSM will say so before it happens, naming the task and the ticket it would be taken from, and will do nothing if you decline. The picker also marks such a task <strong>currently on TICKET-x</strong> while you are still choosing, so you can usually see it coming.</p>

                    <h4>Seeing what is on the other end of a link</h4>

                    <p>Every linked record carries a small <strong>&#9432;</strong> beside it. Click it and a card opens on the spot with the handful of facts you actually wanted &mdash; without leaving the ticket you are reading and without opening a second tab you will forget to close.</p>

                    <p>What the card shows depends on what you are looking at. A <strong>ticket</strong> gives its status, priority, who it is with and who raised it. A <strong>task</strong> gives its status, who it is assigned to, when it is due and how many subtasks are done. A <strong>change</strong> gives its status, its risk and the planned window. A <strong>problem</strong> gives its status and how many tickets are attached to it. A piece of <strong>equipment</strong> gives its tag, make and model, serial number, who holds it and when the warranty runs out. A <strong>contract</strong> gives its supplier and renewal date. A <strong>knowledge article</strong> gives its opening lines.</p>

                    <p>The card is <strong>read-only</strong>, deliberately. It exists so you can tell whether a link is the one you meant, and being able to change a record you only meant to glance at is a good way to change the wrong one. <strong>Open</strong> at the foot of the card takes you to the record itself when you do want to work on it.</p>

                    <p>Press <strong>Escape</strong> to close it, or click anywhere else. Clicking the same <strong>&#9432;</strong> again closes it too. On a phone the card comes up from the bottom of the screen instead, because there is nowhere sensible to float it.</p>

                    <p>The same <strong>&#9432;</strong> appears wherever records are linked to one another &mdash; on a task's links, on the incidents listed against a problem or a change, on the equipment attached to a contract, and on the contracts and tickets listed against a piece of equipment.</p>

                    <p class="help-note">If a card says the record <strong>cannot be shown</strong>, that is the honest answer rather than a fault: it means the record is not one you have access to, or it is no longer there. FreeITSM deliberately gives the same answer to both, because saying which would tell you something about a record you are not entitled to see.</p>

                    <p class="help-note">The &times; on a task pill <strong>unlinks, it does not delete</strong>. The task carries on living in the Tasks module &mdash; it simply stops being connected to this ticket. Deleting a task is done from the task itself, where you can see what you are throwing away. And if you close a ticket that still has unfinished tasks, FreeITSM will say so and let you decide &mdash; it will not stop you, because the remaining work is often somebody else's now.</p>

                    <?php /* PR #515: a linked known error's workaround above the conversation. */ ?>
                    <h4 id="known-error-banner" style="margin-top: var(--space-6, 24px);"><?php echo htmlspecialchars(t('tickets.help.known_error.heading')); ?></h4>
                    <p><?php echo t('tickets.help.known_error.body'); ?></p>
                    <ul>
                        <li><?php echo t('tickets.help.known_error.which'); ?></li>
                        <li><?php echo t('tickets.help.known_error.live'); ?></li>
                    </ul>

                    <?php /* GH #267: live updates. */ ?>
                    <h4 id="live-updates" style="margin-top: var(--space-6, 24px);"><?php echo htmlspecialchars(t('tickets.help.live.heading')); ?></h4>
                    <p><?php echo t('tickets.help.live.body'); ?></p>
                    <ul>
                        <li><?php echo t('tickets.help.live.what'); ?></li>
                        <li><?php echo t('tickets.help.live.safe'); ?></li>
                        <li><?php echo t('tickets.help.live.setting'); ?></li>
                    </ul>

                    <?php /* GH #277: watching a ticket. */ ?>
                    <h4 id="watching" style="margin-top: var(--space-6, 24px);"><?php echo htmlspecialchars(t('tickets.help.watch.heading')); ?></h4>
                    <p><?php echo t('tickets.help.watch.body'); ?></p>
                    <ul>
                        <li><?php echo t('tickets.help.watch.how'); ?></li>
                        <li><?php echo t('tickets.help.watch.others'); ?></li>
                        <li><?php echo t('tickets.help.watch.what'); ?></li>
                        <li><?php echo t('tickets.help.watch.leaver'); ?></li>
                    </ul>
                    <p class="help-note"><?php echo t('tickets.help.watch.note'); ?></p>

                    <?php /* GH #432: participants - end users copied on a ticket's emails. */ ?>
                    <h4 id="participants" style="margin-top: var(--space-6, 24px);"><?php echo htmlspecialchars(t('tickets.help.participants.heading')); ?></h4>
                    <p><?php echo t('tickets.help.participants.body'); ?></p>
                    <ul>
                        <li><?php echo t('tickets.help.participants.how'); ?></li>
                        <li><?php echo t('tickets.help.participants.reply'); ?></li>
                        <li><?php echo t('tickets.help.participants.cc'); /* Ed, 28 Nov 2026: one rule for a Cc */ ?></li>
                        <li><?php echo t('tickets.help.participants.cc_or_participant'); ?></li>
                        <li><?php echo t('tickets.help.participants.auto'); ?></li>
                        <li><?php echo t('tickets.help.participants.who'); ?></li>
                        <li><?php echo t('tickets.help.participants.confidential'); ?></li>
                    </ul>
                    <p class="help-note"><?php echo t('tickets.help.participants.note'); ?></p>
                    <p class="help-note"><?php echo t('tickets.help.participants.auto_reply'); ?></p>

                    <?php /* GH #272: forms on a ticket. */ ?>
                    <h4 id="ticket-forms" style="margin-top: var(--space-6, 24px);"><?php echo htmlspecialchars(t('tickets.help.forms_on_ticket.heading')); ?></h4>
                    <p><?php echo t('tickets.help.forms_on_ticket.body'); ?></p>
                    <ul>
                        <li><?php echo t('tickets.help.forms_on_ticket.switch'); ?></li>
                        <li><?php echo t('tickets.help.forms_on_ticket.how'); ?></li>
                        <li><?php echo t('tickets.help.forms_on_ticket.required'); ?></li>
                    </ul>
                    <p class="help-note"><?php echo t('tickets.help.forms_on_ticket.note'); ?></p>
                </div>

                <!-- Section 4: Working faster — templates, bulk actions, merge & split -->
                <div class="help-section" id="working-faster">
                    <div class="help-section-header">
                        <span class="help-section-num">4</span>
                        <h3><?php echo t('tickets.help.faster.heading'); ?></h3>
                    </div>
                    <p><?php echo t('tickets.help.faster.intro'); ?></p>

                    <p><strong><?php echo t('tickets.help.faster.templates_heading'); ?></strong></p>
                    <p><?php echo t('tickets.help.faster.templates_body'); ?></p>
                    <ul>
                        <li><?php echo t('tickets.help.faster.templates_team'); ?></li>
                        <li><?php echo t('tickets.help.faster.templates_mine'); ?></li>
                    </ul>
                    <!-- GH #565 / #564: templates for departments, and suggesting your own -->
                    <p id="reply-templates-departments"><?php echo t('tickets.help.faster.templates_departments'); ?></p>
                    <p><?php echo t('tickets.help.faster.templates_suggest'); ?></p>
                    <p><?php echo t('tickets.help.faster.templates_decide'); ?></p>
                    <p class="help-note"><?php echo t('tickets.help.faster.templates_tip'); ?></p>

                    <!-- GH #560 / #562: after you reply, and statuses that snooze -->
                    <p id="replying-and-waiting"><strong><?php echo t('tickets.help.faster.waiting_heading'); ?></strong></p>
                    <p><?php echo t('tickets.help.faster.waiting_send'); ?></p>
                    <p><?php echo t('tickets.help.faster.waiting_snooze'); ?></p>
                    <p><?php echo t('tickets.help.faster.waiting_owner'); ?></p>
                    <p><?php echo t('tickets.help.faster.waiting_workflow'); ?></p>
                    <p class="help-note"><?php echo t('tickets.help.faster.waiting_note'); ?></p>

                    <p><strong><?php echo t('tickets.help.faster.select_heading'); ?></strong></p>
                    <p><?php echo t('tickets.help.faster.select_body'); ?></p>
                    <?php /* help-list, not a table: the page already styles this
                             pattern and inventing a new class would be a stylesheet
                             change for one list. */ ?>
                    <div class="help-list">
                        <div><strong><?php echo t('tickets.help.faster.key_click'); ?></strong> &mdash; <?php echo t('tickets.help.faster.key_click_d'); ?></div>
                        <div><strong><?php echo t('tickets.help.faster.key_ctrl'); ?></strong> &mdash; <?php echo t('tickets.help.faster.key_ctrl_d'); ?></div>
                        <div><strong><?php echo t('tickets.help.faster.key_shift'); ?></strong> &mdash; <?php echo t('tickets.help.faster.key_shift_d'); ?></div>
                        <div><strong><?php echo t('tickets.help.faster.key_kb'); ?></strong> &mdash; <?php echo t('tickets.help.faster.key_kb_d'); ?></div>
                    </div>
                    <p><?php echo t('tickets.help.faster.select_actions'); ?></p>
                    <p class="help-note"><?php echo t('tickets.help.faster.select_tip'); ?></p>

                    <p><strong><?php echo t('tickets.help.faster.merge_heading'); ?></strong></p>
                    <p><?php echo t('tickets.help.faster.merge_body'); ?></p>
                    <p class="help-note"><?php echo t('tickets.help.faster.merge_tip'); ?></p>

                    <p><strong><?php echo t('tickets.help.faster.split_heading'); ?></strong></p>
                    <p><?php echo t('tickets.help.faster.split_body'); ?></p>
                    <p class="help-note"><?php echo t('tickets.help.faster.split_tip'); ?></p>

                    <p><strong><?php echo t('tickets.help.faster.undo_heading'); ?></strong></p>
                    <p><?php echo t('tickets.help.faster.undo_body'); ?></p>
                </div>

                <!-- Section 5: Comments & Attachments -->
                <div class="help-section" id="comments-attachments">
                    <div class="help-section-header">
                        <span class="help-section-num">5</span>
                        <div>
                            <h3><?php echo t('tickets.help.comments.heading'); ?></h3>
                            <p><?php echo t('tickets.help.comments.intro'); ?></p>
                        </div>
                    </div>

                    <p><?php echo t('tickets.help.comments.adding_heading'); ?></p>
                    <div class="help-steps">
                        <div class="help-step">
                            <div class="help-step-num">1</div>
                            <div>
                                <?php echo t('tickets.help.comments.step1'); ?>
                            </div>
                        </div>
                        <div class="help-step">
                            <div class="help-step-num">2</div>
                            <div>
                                <?php echo t('tickets.help.comments.step2'); ?>
                            </div>
                        </div>
                        <div class="help-step">
                            <div class="help-step-num">3</div>
                            <div>
                                <?php echo t('tickets.help.comments.step3'); ?>
                            </div>
                        </div>
                    </div>
                    <?php /* GH #306 */ ?>
                    <p class="help-note" style="margin-top: var(--space-3, 12px);"><?php echo t('tickets.help.comments.subject_note'); ?></p>
                    <p class="help-note"><?php echo t('tickets.help.comments.addresses_note'); ?></p>   <?php /* GH #307 */ ?>
                    <p class="help-note"><?php echo t('tickets.help.comments.requester_note'); ?></p>   <?php /* GH #308 */ ?>
                    <p class="help-note"><?php echo t('tickets.help.comments.attachments_note'); ?></p>

                    <p style="margin-top: var(--space-4, 16px);"><?php echo t('tickets.help.comments.files_heading'); ?></p>
                    <p><?php echo t('tickets.help.comments.files_body'); ?></p>

                    <p><?php echo t('tickets.help.comments.audit_heading'); ?></p>
                    <p><?php echo t('tickets.help.comments.audit_body'); ?></p>
                    <?php /* GH #430 */ ?>
                    <p id="complete-history"><?php echo t('tickets.help.comments.audit_timeline_430'); ?></p>
                    <?php /* GH #626 */ ?>
                    <p id="edit-delete-entries"><?php echo t('tickets.help.comments.entries_626'); ?></p>
                    <p><?php echo t('tickets.help.comments.export_heading'); ?></p>
                    <p><?php echo t('tickets.help.comments.export_body'); ?></p>

                    <p class="help-note"><?php echo t('tickets.help.comments.tip'); ?></p>
                </div>

                <!-- Section 5: AI tools -->
                <div class="help-section" id="ai-tools">
                    <div class="help-section-header">
                        <span class="help-section-num">6</span>
                        <div>
                            <h3><?php echo t('tickets.help.ai.heading'); ?></h3>
                            <p><?php echo t('tickets.help.ai.intro'); ?></p>
                        </div>
                    </div>

                    <p><?php echo t('tickets.help.ai.cleanup_heading'); ?></p>
                    <p><?php echo t('tickets.help.ai.cleanup_body'); ?></p>
                    <div class="help-list">
                        <div><?php echo t('tickets.help.ai.cleanup_streams'); ?></div>
                        <div><?php echo t('tickets.help.ai.cleanup_undo'); ?></div>
                        <div><?php echo t('tickets.help.ai.cleanup_tone'); ?></div>
                        <div><?php echo t('tickets.help.ai.cleanup_key'); ?></div>
                        <div><?php echo t('tickets.help.ai.cleanup_prompt'); ?></div>
                    </div>
                    <p class="help-note"><?php echo t('tickets.help.ai.cleanup_tip'); ?></p>

                    <p style="margin-top: var(--space-5, 20px);"><?php echo t('tickets.help.ai.ask_heading'); ?></p>
                    <p><?php echo t('tickets.help.ai.ask_body'); ?></p>
                    <div class="help-list">
                        <div><?php echo t('tickets.help.ai.ask_context'); ?></div>
                        <div><?php echo t('tickets.help.ai.ask_linked'); ?></div>
                        <div><?php echo t('tickets.help.ai.ask_shared'); ?></div>
                    </div>

                    <?php /* Translate a message (Enterprise readiness roadmap item 3). */ ?>
                    <p id="translate" style="margin-top: var(--space-5, 20px);"><?php echo t('tickets.help.ai.translate_heading'); ?></p>
                    <p><?php echo t('tickets.help.ai.translate_body'); ?></p>
                    <div class="help-list">
                        <div><?php echo t('tickets.help.ai.translate_original'); ?></div>
                        <div><?php echo t('tickets.help.ai.translate_kept'); ?></div>
                        <div><?php echo t('tickets.help.ai.translate_setup'); ?></div>
                    </div>
                </div>

                <!-- Section 6: CSAT surveys -->
                <div class="help-section" id="csat">
                    <div class="help-section-header">
                        <span class="help-section-num">7</span>
                        <div>
                            <h3><?php echo t('tickets.help.csat.heading'); ?></h3>
                            <p><?php echo t('tickets.help.csat.intro'); ?></p>
                        </div>
                    </div>

                    <p class="help-note"><?php echo t('tickets.help.csat.switch_note'); ?></p>
                    <p class="help-note"><?php echo t('tickets.help.csat.starters_note'); ?></p>   <?php /* GH #316 */ ?>

                    <p><?php echo t('tickets.help.csat.modes_heading'); ?></p>
                    <div class="help-list">
                        <div><?php echo t('tickets.help.csat.mode_auto'); ?></div>
                        <div><?php echo t('tickets.help.csat.mode_manual'); ?></div>
                        <div><?php echo t('tickets.help.csat.mode_off'); ?></div>
                    </div>
                    <p><?php echo t('tickets.help.csat.modes_choose'); ?></p>

                    <p style="margin-top: var(--space-5, 20px);"><?php echo t('tickets.help.csat.template_heading'); ?></p>
                    <p><?php echo t('tickets.help.csat.template_body'); ?></p>
                    <p class="help-note"><?php echo t('tickets.help.csat.template_tip'); ?></p>

                    <p style="margin-top: var(--space-5, 20px);"><?php echo t('tickets.help.csat.survey_heading'); ?></p>
                    <p><?php echo t('tickets.help.csat.survey_body'); ?></p>
                    <div class="help-list">
                        <div><?php echo t('tickets.help.csat.survey_stars'); ?></div>
                        <div><?php echo t('tickets.help.csat.survey_emojis'); ?></div>
                    </div>
                    <p><?php echo t('tickets.help.csat.survey_store'); ?></p>

                    <p style="margin-top: var(--space-5, 20px);"><?php echo t('tickets.help.csat.chat_heading'); ?></p>
                    <p><?php echo t('tickets.help.csat.chat_body'); ?></p>
                    <p class="help-note"><?php echo t('tickets.help.csat.chat_rules'); ?></p>

                    <p style="margin-top: var(--space-5, 20px);"><?php echo t('tickets.help.csat.analytics_heading'); ?></p>
                    <p><?php echo t('tickets.help.csat.analytics_body'); ?></p>
                    <p><?php echo t('tickets.help.csat.analytics_filters'); ?></p>
                    <?php if ($showTenancyHelp): ?>
                        <p><?php echo t('tickets.help.csat.analytics_company'); ?></p>
                    <?php endif; ?>
                    <div class="help-cards cols-3">
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.csat.card_kpi_title'); ?></strong>
                            <span><?php echo t('tickets.help.csat.card_kpi_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.csat.card_dist_title'); ?></strong>
                            <span><?php echo t('tickets.help.csat.card_dist_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.csat.card_leader_title'); ?></strong>
                            <span><?php echo t('tickets.help.csat.card_leader_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.csat.card_recent_title'); ?></strong>
                            <span><?php echo t('tickets.help.csat.card_recent_body'); ?></span>
                        </div>
                    </div>
                    <p class="help-note"><?php echo t('tickets.help.csat.analytics_tip'); ?></p>

                    <p style="margin-top: var(--space-5, 20px);"><?php echo t('tickets.help.csat.one_heading'); ?></p>
                    <p><?php echo t('tickets.help.csat.one_body'); ?></p>
                </div>

                <!-- Section 7: User management -->
                <div class="help-section" id="user-management">
                    <div class="help-section-header">
                        <span class="help-section-num">8</span>
                        <div>
                            <h3><?php echo t('tickets.help.users.heading'); ?></h3>
                            <p><?php echo t('tickets.help.users.intro'); ?></p>
                        </div>
                    </div>

                    <p><?php echo t('tickets.help.users.p_intro'); ?></p>

                    <p style="margin-top: var(--space-4, 16px);"><?php echo t('tickets.help.users.add_heading'); ?></p>
                    <p><?php echo t('tickets.help.users.add_body'); ?></p>
                    <div class="help-list">
                        <div><?php echo t('tickets.help.users.add_email'); ?></div>
                        <div><?php echo t('tickets.help.users.add_names'); ?></div>
                        <div><?php echo t('tickets.help.users.add_password'); ?></div>
                        <div><?php echo t('tickets.help.users.add_details'); ?></div>
                    </div>

                    <p style="margin-top: var(--space-4, 16px);"><?php echo t('tickets.help.users.edit_heading'); ?></p>
                    <p><?php echo t('tickets.help.users.edit_body'); ?></p>
                    <p><?php echo t('tickets.help.users.company_body'); ?></p>
                    <p><?php echo t('tickets.help.users.signin_body'); ?></p>

                    <p style="margin-top: var(--space-4, 16px);"><?php echo t('tickets.help.users.managed_heading'); ?></p>
                    <p><?php echo t('tickets.help.users.managed_body'); ?></p>
                    <p><?php echo t('tickets.help.users.source_body'); ?></p>
                    <p><?php echo t('tickets.help.users.add_book_body'); ?></p>

                    <p style="margin-top: var(--space-4, 16px);"><?php echo t('tickets.help.users.managers_heading'); ?></p>
                    <p><?php echo t('tickets.help.users.managers_body'); ?></p>
                    <p><?php echo t('tickets.help.users.managers_sources'); ?></p>
                    <p><?php echo t('tickets.help.users.managers_rules'); ?></p>

                    <p style="margin-top: var(--space-4, 16px);"><?php echo t('tickets.help.users.delete_heading'); ?></p>
                    <p><?php echo t('tickets.help.users.delete_body'); ?></p>
                    <p class="help-note"><?php echo t('tickets.help.users.tip'); ?></p>

                    <p style="margin-top: 22px;"><?php echo t('tickets.help.users.groups_heading'); ?></p>
                    <p><?php echo t('tickets.help.users.groups_body'); ?></p>
                    <div class="help-list">
                        <div><?php echo t('tickets.help.users.groups_make'); ?></div>
                        <div><?php echo t('tickets.help.users.groups_add'); ?></div>
                        <div><?php echo t('tickets.help.users.groups_expiry'); ?></div>
                        <div><?php echo t('tickets.help.users.groups_uses'); ?></div>
                    </div>
                    <p class="help-note"><?php echo t('tickets.help.users.groups_admin'); ?></p>

                    <?php /* #659 follow-up: groups filled from the directory - drawn, and what to check.
                             The (?) beside Directory groups, a form question's Chosen people groups and
                             cost centre Observers opens here. */ ?>
                    <div id="groups-from-directory">
                        <p style="margin-top: var(--space-5, 20px);"><?php echo t('tickets.help.users.dirg_heading'); ?></p>
                        <p><?php echo t('tickets.help.users.dirg_body'); ?></p>
                        <p><?php echo t('tickets.help.users.dirg_diagram'); ?></p>
                        <ol class="dirg-flow">
                            <?php for ($i = 1; $i <= 5; $i++): ?>
                            <li<?php echo $i === 4 ? ' class="dirg-copy"' : ''; ?>>
                                <strong><span class="dirg-n"><?php echo $i; ?></span><?php echo t('tickets.help.users.dirg_step' . $i . '_t'); ?></strong>
                                <?php echo t('tickets.help.users.dirg_step' . $i . '_b'); ?>
                                <?php if ($i === 4): ?><span class="dirg-copy-note"><?php echo t('tickets.help.users.dirg_arrow_copy'); ?></span><?php endif; ?>
                            </li>
                            <?php endfor; ?>
                        </ol>
                        <p><?php echo t('tickets.help.users.dirg_why'); ?></p>
                        <table class="dirg-why">
                            <thead><tr>
                                <th><?php echo t('tickets.help.users.dirg_col_see'); ?></th>
                                <th><?php echo t('tickets.help.users.dirg_col_why'); ?></th>
                                <th><?php echo t('tickets.help.users.dirg_col_do'); ?></th>
                            </tr></thead>
                            <tbody>
                            <?php for ($i = 1; $i <= 7; $i++): ?>
                                <tr>
                                    <td><strong><?php echo t('tickets.help.users.dirg_r' . $i . '_see'); ?></strong></td>
                                    <td><?php echo t('tickets.help.users.dirg_r' . $i . '_why'); ?></td>
                                    <td><?php echo t('tickets.help.users.dirg_r' . $i . '_do'); ?></td>
                                </tr>
                            <?php endfor; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Section 8: Dashboard -->
                <div class="help-section" id="dashboard">
                    <div class="help-section-header">
                        <span class="help-section-num">9</span>
                        <div>
                            <h3><?php echo t('tickets.help.dash.heading'); ?></h3>
                            <p><?php echo t('tickets.help.dash.intro'); ?></p>
                        </div>
                    </div>
                    <div class="help-steps">
                        <div class="help-step">
                            <div class="help-step-num">1</div>
                            <div>
                                <?php echo t('tickets.help.dash.step1'); ?>
                            </div>
                        </div>
                        <div class="help-step">
                            <div class="help-step-num">2</div>
                            <div>
                                <?php echo t('tickets.help.dash.step2'); ?>
                            </div>
                        </div>
                        <div class="help-step">
                            <div class="help-step-num">3</div>
                            <div>
                                <?php echo t('tickets.help.dash.step3'); ?>
                            </div>
                        </div>
                        <div class="help-step">
                            <div class="help-step-num">4</div>
                            <div>
                                <?php echo t('tickets.help.dash.step4'); ?>
                            </div>
                        </div>
                    </div>
                    <p><?php echo t('tickets.help.dash.examples'); ?></p>
                    <p class="help-note"><?php echo t('tickets.help.dash.tip'); ?></p>
                </div>

                <!-- Section 9: Calendar & Rota (highlighted) -->
                <div class="help-section" id="calendar-rota">
                    <div class="help-section-header">
                        <span class="help-section-num">10</span>
                        <h3><?php echo t('tickets.help.cal_rota.heading'); ?></h3>
                    </div>
                    <p><?php echo t('tickets.help.cal_rota.intro'); ?></p>
                    <p class="help-note"><?php echo t('tickets.help.cal_rota.switch_note'); ?></p>

                    <p><?php echo t('tickets.help.cal_rota.cal_heading'); ?></p>
                    <p><?php echo t('tickets.help.cal_rota.cal_body'); ?></p>
                    <div class="help-list">
                        <div><?php echo t('tickets.help.cal_rota.cal_month'); ?></div>
                        <div><?php echo t('tickets.help.cal_rota.cal_week'); ?></div>
                        <div><?php echo t('tickets.help.cal_rota.cal_day'); ?></div>
                    </div>

                    <p style="margin-top: var(--space-4, 16px);"><?php echo t('tickets.help.cal_rota.cal_scope'); ?></p>
                    <p><?php echo t('tickets.help.cal_rota.cal_edit'); ?></p>

                    <!-- Prominent Calendar Sync callout -->
                    <a href="help-calendar-sync.php" style="display:flex;align-items:center;gap:18px;padding:var(--space-5, 20px) var(--space-6, 24px);margin:var(--space-6, 24px) 0;background:linear-gradient(135deg, #b45309 0%, #7c2d12 100%);color:white;border-radius:12px;text-decoration:none;box-shadow:0 4px 12px rgba(180,83,9,0.25);transition:transform 0.15s, box-shadow 0.15s;" onmouseover="this.style.transform='translateY(-2px)';this.style.boxShadow='0 6px 16px rgba(180,83,9,0.35)';" onmouseout="this.style.transform='translateY(0)';this.style.boxShadow='0 4px 12px rgba(180,83,9,0.25)';">
                        <div style="flex-shrink:0;width:56px;height:56px;border-radius:12px;background:rgba(255,255,255,0.15);display:flex;align-items:center;justify-content:center;">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:30px;height:30px;"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line><polyline points="9,16 11,18 15,14"></polyline></svg>
                        </div>
                        <div style="flex:1;">
                            <div style="font-size:var(--font-size-2xl, 18px);font-weight:700;margin-bottom:var(--space-1, 4px);">Calendar Sync &mdash; full guide</div>
                            <div style="font-size:var(--font-size-md, 13px);opacity:0.9;line-height:1.5;">Put your scheduled tickets in the calendar you actually use. Subscription links vs Microsoft 365, the Azure permission and its blast radius, which mailbox is whose, changes coming back from Outlook, the scheduled job vs notifications, and troubleshooting.</div>
                        </div>
                        <div style="flex-shrink:0;font-size:var(--font-size-4xl, 24px);opacity:0.7;">&rarr;</div>
                    </a>

                    <p style="margin-top: var(--space-4, 16px);"><?php echo t('tickets.help.cal_rota.rota_heading'); ?></p>
                    <p><?php echo t('tickets.help.cal_rota.rota_body'); ?></p>
                    <div class="help-steps">
                        <div class="help-step">
                            <div class="help-step-num">1</div>
                            <div>
                                <?php echo t('tickets.help.cal_rota.rota_step1'); ?>
                            </div>
                        </div>
                        <div class="help-step">
                            <div class="help-step-num">2</div>
                            <div>
                                <?php echo t('tickets.help.cal_rota.rota_step2'); ?>
                            </div>
                        </div>
                        <div class="help-step">
                            <div class="help-step-num">3</div>
                            <div>
                                <?php echo t('tickets.help.cal_rota.rota_step3'); ?>
                            </div>
                        </div>
                        <div class="help-step">
                            <div class="help-step-num">4</div>
                            <div>
                                <?php echo t('tickets.help.cal_rota.rota_step4'); ?>
                            </div>
                        </div>
                        <div class="help-step">
                            <div class="help-step-num">5</div>
                            <div>
                                <?php echo t('tickets.help.cal_rota.rota_step5'); ?>
                            </div>
                        </div>
                        <div class="help-step">
                            <div class="help-step-num">6</div>
                            <div>
                                <?php echo t('tickets.help.cal_rota.rota_step6'); ?>
                            </div>
                        </div>
                    </div>

                    <p class="help-note"><?php echo t('tickets.help.cal_rota.tip'); ?></p>
                </div>

                <!-- Section 10: Settings -->
                <div class="help-section" id="settings" data-cap="tickets.manage">
                    <div class="help-section-header">
                        <span class="help-section-num">11</span>
                        <div>
                            <h3><?php echo t('tickets.help.settings.heading'); ?></h3>
                            <p><?php echo t('tickets.help.settings.intro'); ?></p>
                        </div>
                    </div>

                    <!-- Prominent SLA Management callout -->
                    <a href="help-sla.php" style="display:flex;align-items:center;gap:18px;padding:var(--space-5, 20px) var(--space-6, 24px);margin-bottom:var(--space-6, 24px);background:linear-gradient(135deg, #0078d4 0%, #005a9e 100%);color:white;border-radius:12px;text-decoration:none;box-shadow:0 4px 12px rgba(0,120,212,0.25);transition:transform 0.15s, box-shadow 0.15s;" onmouseover="this.style.transform='translateY(-2px)';this.style.boxShadow='0 6px 16px rgba(0,120,212,0.35)';" onmouseout="this.style.transform='translateY(0)';this.style.boxShadow='0 4px 12px rgba(0,120,212,0.25)';">
                        <div style="flex-shrink:0;width:56px;height:56px;border-radius:12px;background:rgba(255,255,255,0.15);display:flex;align-items:center;justify-content:center;">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:30px;height:30px;"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
                        </div>
                        <div style="flex:1;">
                            <div style="font-size:var(--font-size-2xl, 18px);font-weight:700;margin-bottom:var(--space-1, 4px);"><?php echo t('tickets.help.settings.sla_callout_title'); ?></div>
                            <div style="font-size:var(--font-size-md, 13px);opacity:0.9;line-height:1.5;"><?php echo t('tickets.help.settings.sla_callout_body'); ?></div>
                        </div>
                        <div style="flex-shrink:0;font-size:var(--font-size-4xl, 24px);opacity:0.7;">&rarr;</div>
                    </a>

                    <!-- Prominent Mailbox Authentication callout -->
                    <a href="help-mailbox-auth.php" style="display:flex;align-items:center;gap:18px;padding:var(--space-5, 20px) var(--space-6, 24px);margin-bottom:var(--space-6, 24px);background:linear-gradient(135deg, #4f46e5 0%, #3730a3 100%);color:white;border-radius:12px;text-decoration:none;box-shadow:0 4px 12px rgba(79,70,229,0.25);transition:transform 0.15s, box-shadow 0.15s;" onmouseover="this.style.transform='translateY(-2px)';this.style.boxShadow='0 6px 16px rgba(79,70,229,0.35)';" onmouseout="this.style.transform='translateY(0)';this.style.boxShadow='0 4px 12px rgba(79,70,229,0.25)';">
                        <div style="flex-shrink:0;width:56px;height:56px;border-radius:12px;background:rgba(255,255,255,0.15);display:flex;align-items:center;justify-content:center;">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:30px;height:30px;"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path><polyline points="22,6 12,13 2,6"></polyline></svg>
                        </div>
                        <div style="flex:1;">
                            <div style="font-size:var(--font-size-2xl, 18px);font-weight:700;margin-bottom:var(--space-1, 4px);">Mailbox Authentication — Admin Guide</div>
                            <div style="font-size:var(--font-size-md, 13px);opacity:0.9;line-height:1.5;">Connect a Microsoft 365 or Google mailbox: delegated vs app-only, the "reading from the right inbox" safeguards, email aliases, OAuth scopes &amp; Azure setup, and troubleshooting.</div>
                        </div>
                        <div style="flex-shrink:0;font-size:var(--font-size-4xl, 24px);opacity:0.7;">&rarr;</div>
                    </a>

                    <!-- Prominent Automatic emails & signatures callout -->
                    <a href="help-email-templates.php" style="display:flex;align-items:center;gap:18px;padding:var(--space-5, 20px) var(--space-6, 24px);margin-bottom:var(--space-6, 24px);background:linear-gradient(135deg, #0f766e 0%, #115e59 100%);color:white;border-radius:12px;text-decoration:none;box-shadow:0 4px 12px rgba(15,118,110,0.25);transition:transform 0.15s, box-shadow 0.15s;" onmouseover="this.style.transform='translateY(-2px)';this.style.boxShadow='0 6px 16px rgba(15,118,110,0.35)';" onmouseout="this.style.transform='translateY(0)';this.style.boxShadow='0 4px 12px rgba(15,118,110,0.25)';">
                        <div style="flex-shrink:0;width:56px;height:56px;border-radius:12px;background:rgba(255,255,255,0.15);display:flex;align-items:center;justify-content:center;">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:30px;height:30px;"><path d="M3 17c3.5 0 3.5-10 7-10s3.5 10 7 10c1.5 0 2.5-.7 4-2"></path><line x1="3" y1="21" x2="21" y2="21"></line></svg>
                        </div>
                        <div style="flex:1;">
                            <div style="font-size:var(--font-size-2xl, 18px);font-weight:700;margin-bottom:var(--space-1, 4px);">Automatic emails &amp; signatures — Admin Guide</div>
                            <div style="font-size:var(--font-size-md, 13px);opacity:0.9;line-height:1.5;">Merge codes and <code style="background:rgba(255,255,255,0.18);padding:1px 5px;border-radius:var(--radius-sm, 4px);">[ticket_url]</code>, the public web address links depend on, limiting a template to particular senders, checking who would get what, and per-analyst signatures.</div>
                        </div>
                        <div style="flex-shrink:0;font-size:var(--font-size-4xl, 24px);opacity:0.7;">&rarr;</div>
                    </a>

                    <div class="help-cards cols-3">
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.settings.card_dept_title'); ?></strong>
                            <span><?php echo t('tickets.help.settings.card_dept_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.settings.card_types_title'); ?></strong>
                            <span><?php echo t('tickets.help.settings.card_types_body'); ?></span>
                        </div>
                        <?php /* GH #230 */ ?>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.settings.card_type_rules_title'); ?></strong>
                            <span><?php echo t('tickets.help.settings.card_type_rules_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.settings.card_priorities_title'); ?></strong>
                            <span><?php echo t('tickets.help.settings.card_priorities_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.settings.card_statuses_title'); ?></strong>
                            <span><?php echo t('tickets.help.settings.card_statuses_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.settings.card_categories_title'); ?></strong>
                            <span><?php echo t('tickets.help.settings.card_categories_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.settings.card_sla_title'); ?></strong>
                            <span><?php echo t('tickets.help.settings.card_sla_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.settings.card_email_title'); ?></strong>
                            <span><?php echo t('tickets.help.settings.card_email_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.settings.card_custom_title'); ?></strong>
                            <span><?php echo t('tickets.help.settings.card_custom_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.settings.card_templates_title'); ?></strong>
                            <span><?php echo t('tickets.help.settings.card_templates_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.settings.card_cleanup_title'); ?></strong>
                            <span><?php echo t('tickets.help.settings.card_cleanup_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.settings.card_csat_title'); ?></strong>
                            <span><?php echo t('tickets.help.settings.card_csat_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.settings.card_checklists_title'); ?></strong>
                            <span><?php echo t('tickets.help.settings.card_checklists_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.settings.card_mandatory_title'); ?></strong>
                            <span><?php echo t('tickets.help.settings.card_mandatory_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.settings.card_custom_fields_title'); ?></strong>
                            <span><?php echo t('tickets.help.settings.card_custom_fields_body'); ?></span>
                        </div>
                    </div>

                    <p><?php echo t('tickets.help.settings.email_heading'); ?></p>
                    <p><?php echo t('tickets.help.settings.email_body'); ?></p>
                    <div class="help-steps">
                        <div class="help-step">
                            <div class="help-step-num">1</div>
                            <div>
                                <?php echo t('tickets.help.settings.email_step1'); ?>
                            </div>
                        </div>
                        <div class="help-step">
                            <div class="help-step-num">2</div>
                            <div>
                                <?php echo t('tickets.help.settings.email_step2'); ?>
                            </div>
                        </div>
                        <div class="help-step">
                            <div class="help-step-num">3</div>
                            <div>
                                <?php echo t('tickets.help.settings.email_step3'); ?>
                            </div>
                        </div>
                    </div>
                    <?php /* GH #120: the two General settings that decide where email replies go. */ ?>
                    <p class="help-note"><?php echo t('tickets.help.settings.email_thread_note'); ?></p>
                    <p class="help-note"><?php echo t('tickets.help.settings.email_reply_to_note'); ?></p>
                    <?php /* GH #270: Basic IMAP's "Save a copy of sent mail" switch in the mailbox modal. */ ?>
                    <p class="help-note"><?php echo t('tickets.help.settings.email_sent_copy_note'); ?></p>

                    <?php /* #1694 - the one-off closing message. It is configured
                             in a template, so it is documented beside templates,
                             and it is the only merge code an analyst types. */ ?>
                    <p style="margin-top: var(--space-6, 24px);"><?php echo t('tickets.help.settings.closemsg_heading'); ?></p>
                    <p><?php echo t('tickets.help.settings.closemsg_body'); ?></p>
                    <p class="help-note"><?php echo t('tickets.help.settings.closemsg_note'); ?></p>

                    <!-- Categories, category at close, resolution codes (#1540-#1548) -->
                    <p style="margin-top: var(--space-6, 24px);"><?php echo t('tickets.help.settings.cat_heading'); ?></p>
                    <p><?php echo t('tickets.help.settings.cat_body'); ?></p>
                    <div class="help-cards cols-3">
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.settings.cat_card_one_title'); ?></strong>
                            <span><?php echo t('tickets.help.settings.cat_card_one_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.settings.cat_card_close_title'); ?></strong>
                            <span><?php echo t('tickets.help.settings.cat_card_close_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.settings.cat_card_res_title'); ?></strong>
                            <span><?php echo t('tickets.help.settings.cat_card_res_body'); ?></span>
                        </div>
                    </div>
                    <div class="help-list">
                        <div><?php echo t('tickets.help.settings.cat_rule_off'); ?></div>
                        <div><?php echo t('tickets.help.settings.cat_rule_levels'); ?></div>
                        <div><?php echo t('tickets.help.settings.cat_rule_picker'); /* GH #549 */ ?></div>
                        <div><?php echo t('tickets.help.settings.cat_rule_type'); ?></div>
                        <div><?php echo t('tickets.help.settings.cat_rule_typechange'); ?></div>
                        <div><?php echo t('tickets.help.settings.cat_rule_portal'); ?></div>
                        <div><?php echo t('tickets.help.settings.cat_rule_retire'); ?></div>
                        <div><?php echo t('tickets.help.settings.cat_rule_report'); ?></div>
                        <div><?php echo t('tickets.help.settings.cat_rule_workflow'); /* GH #298 */ ?></div>
                    </div>
                    <p class="help-note"><?php echo t('tickets.help.settings.cat_tip'); ?></p>

                    <p class="help-note"><?php echo t('tickets.help.settings.tip'); ?></p>
                </div>

                <!-- Section 11: Quick Tips -->
                <div class="help-section" id="tips">
                    <div class="help-section-header">
                        <span class="help-section-num">12</span>
                        <h3><?php echo t('tickets.help.tips.heading'); ?></h3>
                    </div>
                    <div class="help-cards">
                        <div class="help-card row">
                            <div class="help-card-icon">&#128269;</div>
                            <div><strong><?php echo t('tickets.help.tips.search_title'); ?></strong><br><?php echo t('tickets.help.tips.search_body'); ?></div>
                        </div>
                        <div class="help-card row">
                            <div class="help-card-icon">&#9200;</div>
                            <div><strong><?php echo t('tickets.help.tips.sla_title'); ?></strong><br><?php echo t('tickets.help.tips.sla_body'); ?></div>
                        </div>
                        <div class="help-card row">
                            <div class="help-card-icon">&#128233;</div>
                            <div><strong><?php echo t('tickets.help.tips.reply_title'); ?></strong><br><?php echo t('tickets.help.tips.reply_body'); ?></div>
                        </div>
                        <div class="help-card row">
                            <div class="help-card-icon">&#128101;</div>
                            <div><strong><?php echo t('tickets.help.tips.reply_to_title'); ?></strong><br><?php echo t('tickets.help.tips.reply_to_body'); ?></div>
                        </div>
                        <div class="help-card row">
                            <div class="help-card-icon">&#128203;</div>
                            <div><strong><?php echo t('tickets.help.tips.trail_title'); ?></strong><br><?php echo t('tickets.help.tips.trail_body'); ?></div>
                        </div>
                        <div class="help-card row">
                            <div class="help-card-icon">&#128200;</div>
                            <div><strong><?php echo t('tickets.help.tips.dash_title'); ?></strong><br><?php echo t('tickets.help.tips.dash_body'); ?></div>
                        </div>
                        <div class="help-card row">
                            <div class="help-card-icon">&#128197;</div>
                            <div><strong><?php echo t('tickets.help.tips.rota_title'); ?></strong><br><?php echo t('tickets.help.tips.rota_body'); ?></div>
                        </div>
                        <div class="help-card row">
                            <div class="help-card-icon">&#129032;</div>
                            <div><strong><?php echo t('tickets.help.tips.drag_title'); ?></strong><br><?php echo t('tickets.help.tips.drag_body'); ?></div>
                        </div>
                        <div class="help-card row">
                            <div class="help-card-icon">&#128471;</div>
                            <div><strong><?php echo t('tickets.help.tips.dbl_title'); ?></strong><br><?php echo t('tickets.help.tips.dbl_body'); ?></div>
                        </div>
                        <div class="help-card row">
                            <div class="help-card-icon">&#128499;</div>
                            <div><strong><?php echo t('tickets.help.tips.rightclick_title'); ?></strong><br><?php echo t('tickets.help.tips.rightclick_body'); ?></div>
                        </div>
                        <div class="help-card row">
                            <div class="help-card-icon">&#10024;</div>
                            <div><strong><?php echo t('tickets.help.tips.ai_title'); ?></strong><br><?php echo t('tickets.help.tips.ai_body'); ?></div>
                        </div>
                        <div class="help-card row">
                            <div class="help-card-icon">&#11088;</div>
                            <div><strong><?php echo t('tickets.help.tips.feedback_title'); ?></strong><br><?php echo t('tickets.help.tips.feedback_body'); ?></div>
                        </div>
                        <div class="help-card row">
                            <div class="help-card-icon">&#128100;</div>
                            <div><strong><?php echo t('tickets.help.tips.precreate_title'); ?></strong><br><?php echo t('tickets.help.tips.precreate_body'); ?></div>
                        </div>
                    </div>
                </div>

                <?php if ($showTenancyHelp): ?>
                <!-- Section 12: Companies & email routing (multi-tenancy) -->
                <div class="help-section" id="companies">
                    <div class="help-section-header">
                        <span class="help-section-num">13</span>
                        <div>
                            <h3><?php echo t('tickets.help.companies.heading'); ?></h3>
                            <p><?php echo t('tickets.help.companies.intro'); ?></p>
                        </div>
                    </div>

                    <p><?php echo t('tickets.help.companies.switcher_body'); ?></p>
                    <p><?php echo t('tickets.help.companies.switcher_remember'); ?></p>

                    <!-- Two kinds of mailbox -->
                    <p style="margin-top: var(--space-2, 8px);"><?php echo t('tickets.help.companies.mailboxes_heading'); ?></p>
                    <div class="help-cards">
                        <div class="help-card">
                            <div class="help-card-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 10c0 7-9 12-9 12s-9-5-9-12a9 9 0 0 1 18 0z"></path><circle cx="12" cy="10" r="3"></circle></svg>
                            </div>
                            <h4><?php echo t('tickets.help.companies.card_pinned_title'); ?></h4>
                            <p><?php echo t('tickets.help.companies.card_pinned_body'); ?></p>
                        </div>
                        <div class="help-card">
                            <div class="help-card-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 12h-6l-2 3h-4l-2-3H2"></path><path d="M5.45 5.11L2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"></path></svg>
                            </div>
                            <h4><?php echo t('tickets.help.companies.card_shared_title'); ?></h4>
                            <p><?php echo t('tickets.help.companies.card_shared_body'); ?></p>
                        </div>
                    </div>

                    <!-- How a shared mailbox decides which company -->
                    <p style="margin-top: var(--space-5, 20px);"><?php echo t('tickets.help.companies.routing_heading'); ?></p>
                    <p><?php echo t('tickets.help.companies.routing_body'); ?></p>
                    <div class="help-flow">
                        <div class="help-flow-step"><?php echo t('tickets.help.companies.flow_reply'); ?></div>
                        <div class="help-flow-arrow">&rarr;</div>
                        <div class="help-flow-step"><?php echo t('tickets.help.companies.flow_sender'); ?></div>
                        <div class="help-flow-arrow">&rarr;</div>
                        <div class="help-flow-step"><?php echo t('tickets.help.companies.flow_domain'); ?></div>
                        <div class="help-flow-arrow">&rarr;</div>
                        <div class="help-flow-step"><?php echo t('tickets.help.companies.flow_triage'); ?></div>
                    </div>
                    <div class="help-list">
                        <div><?php echo t('tickets.help.companies.rule_reply'); ?></div>
                        <div><?php echo t('tickets.help.companies.rule_sender'); ?></div>
                        <div><?php echo t('tickets.help.companies.rule_domain'); ?></div>
                        <div><?php echo t('tickets.help.companies.rule_triage'); ?></div>
                    </div>

                    <!-- Domains & specific senders -->
                    <p style="margin-top: var(--space-5, 20px);"><?php echo t('tickets.help.companies.keys_heading'); ?></p>
                    <p><?php echo t('tickets.help.companies.keys_body'); ?></p>
                    <div class="help-cards cols-3">
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.companies.card_domains_title'); ?></strong>
                            <span><?php echo t('tickets.help.companies.card_domains_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.companies.card_senders_title'); ?></strong>
                            <span><?php echo t('tickets.help.companies.card_senders_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.companies.card_public_title'); ?></strong>
                            <span><?php echo t('tickets.help.companies.card_public_body'); ?></span>
                        </div>
                    </div>

                    <!-- Triage queue -->
                    <p style="margin-top: var(--space-5, 20px);"><?php echo t('tickets.help.companies.triage_heading'); ?></p>
                    <p><?php echo t('tickets.help.companies.triage_body'); ?></p>
                    <div class="help-list">
                        <div><?php echo t('tickets.help.companies.triage_create'); ?></div>
                        <div><?php echo t('tickets.help.companies.triage_assign'); ?></div>
                        <div><?php echo t('tickets.help.companies.triage_sweep'); ?></div>
                    </div>
                    <p class="help-note"><?php echo t('tickets.help.companies.triage_tip'); ?></p>

                    <!-- Routing test -->
                    <p style="margin-top: var(--space-5, 20px);"><?php echo t('tickets.help.companies.test_heading'); ?></p>
                    <p><?php echo t('tickets.help.companies.test_body'); ?></p>

                    <!-- Data separation -->
                    <p style="margin-top: var(--space-5, 20px);"><?php echo t('tickets.help.companies.privacy_heading'); ?></p>
                    <p><?php echo t('tickets.help.companies.privacy_body'); ?></p>

                    <!-- Per-company settings -->
                    <p style="margin-top: var(--space-5, 20px);"><?php echo t('tickets.help.companies.settings_heading'); ?></p>
                    <p><?php echo t('tickets.help.companies.settings_body'); ?></p>
                    <div class="help-cards cols-3">
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.companies.settings_custom_title'); ?></strong>
                            <span><?php echo t('tickets.help.companies.settings_custom_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.companies.settings_global_title'); ?></strong>
                            <span><?php echo t('tickets.help.companies.settings_global_body'); ?></span>
                        </div>
                    </div>
                    <!-- One board across every company (#1554) -->
                    <p style="margin-top: var(--space-5, 20px);"><?php echo t('tickets.help.companies.allview_heading'); ?></p>
                    <p><?php echo t('tickets.help.companies.allview_body'); ?></p>
                    <div class="help-cards cols-3">
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.companies.allview_card_scope_title'); ?></strong>
                            <span><?php echo t('tickets.help.companies.allview_card_scope_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.companies.allview_card_props_title'); ?></strong>
                            <span><?php echo t('tickets.help.companies.allview_card_props_body'); ?></span>
                        </div>
                        <div class="help-card">
                            <strong><?php echo t('tickets.help.companies.allview_card_new_title'); ?></strong>
                            <span><?php echo t('tickets.help.companies.allview_card_new_body'); ?></span>
                        </div>
                    </div>
                    <div class="help-list">
                        <div><?php echo t('tickets.help.companies.allview_rule_chip'); ?></div>
                        <div><?php echo t('tickets.help.companies.allview_rule_reply'); ?></div>
                        <div><?php echo t('tickets.help.companies.allview_rule_knowledge'); ?></div>
                        <div><?php echo t('tickets.help.companies.allview_rule_trash'); ?></div>
                        <div><?php echo t('tickets.help.companies.allview_rule_other'); ?></div>
                    </div>


                    <p class="help-note"><?php echo t('tickets.help.companies.tip'); ?></p>
                </div>
                <?php endif; ?>

                <!-- WhatsApp channel -->
                <div class="help-section" id="whatsapp">
                    <div class="help-section-header">
                        <span class="help-section-num"><?php echo $showTenancyHelp ? 14 : 13; ?></span>
                        <div>
                            <h3>WhatsApp &amp; Telegram channels</h3>
                            <p>Let customers chat with an analyst over WhatsApp or Telegram — each message becomes a ticket, just like email.</p>
                        </div>
                    </div>
                    <p>
                        Add a channel under <strong>Settings &rarr; Messaging</strong> (provider = Twilio or Meta, plus the
                        WhatsApp number and credentials). Each channel shows a <strong>webhook URL</strong> — paste it into your
                        provider so inbound messages reach this install.
                    </p>
                    <p>
                        An inbound message opens a new ticket (tagged with the <strong>WhatsApp</strong> origin) or threads into
                        the customer's open one. Reply from the <strong>inline composer</strong> in the reading pane — the
                        <strong>Suggest</strong> button drafts a reply with AI and <strong>Summarise</strong> writes a summary
                        into the ticket notes. WhatsApp only allows free-text replies within <strong>24 hours</strong> of the
                        customer's last message; after that the composer offers a <strong>template picker</strong> instead &mdash;
                        pick a pre-approved template (set up under Settings &rarr; Messaging), fill its blanks, and send to
                        re-open the conversation.
                    </p>
                    <?php /* GH #452 */ ?>
                    <p id="reply-sender">
                        <strong>Who sent each reply.</strong> A reply from a ticket - email or any chat channel - records the
                        analyst who sent it: the thread shows <em>by Jane</em> beside it, and the ticket's Audit says
                        <em>Reply sent</em>. In the chat the reply comes from the channel, as before, unless the channel's
                        <strong>Replies say who sent them</strong> (Settings &rarr; Messaging) starts each reply with the
                        analyst's name, or their name and the ticket's team: <em>Jane (Service Desk): Thanks, we are on it.</em>
                        A pre-approved template is always sent as approved, with no name.
                    </p>
                    <?php /* GH #563 */ ?>
                    <p id="reply-drafts">
                        <strong>Drafts.</strong> What you write in <strong>Reply</strong> or <strong>Forward</strong> is kept as a
                        draft while you type (<em>Saved as a draft at 14:32</em>) and when you close the window, so you can go and
                        read something else and carry on: press Reply (or Forward) on the same ticket and it is back, with
                        <strong>Discard</strong> beside it if you would rather start again. A reply and a forward on one ticket are
                        separate drafts. Only you can see yours; sending it or discarding it deletes it. Attachments are not kept
                        with a draft - add them again before sending. A reply you opened and never typed in leaves no draft.
                        Switched on or off for everyone under <strong>Tickets &rarr; Settings &rarr; General &rarr; Drafts</strong>
                        (on unless changed).
                    </p>
                    <p class="help-note">
                        Testing on a laptop? Providers can only reach a public address, so run a tunnel
                        (e.g. <code>ngrok http 80</code>) and use the HTTPS URL it gives you as the webhook host. See the
                        <a href="https://github.com/edmozley/freeitsm/wiki/WhatsApp" target="_blank" rel="noopener">WhatsApp wiki page</a> for a full walkthrough.
                    </p>

                    <h4>Telegram</h4>
                    <p>
                        Create a bot by messaging <strong>@BotFather</strong> in Telegram (<code>/newbot</code>) and copy the token it gives you.
                        In <strong>Settings &rarr; Messaging</strong>, add a channel with provider <strong>Telegram</strong>, paste the
                        <strong>Bot token</strong>, click <strong>Generate</strong> for a secret token, and <strong>Save</strong>. Then click
                        <strong>Connect</strong>: FreeITSM tells Telegram to deliver the bot's messages to this install. Telegram only delivers to an
                        <strong>https://</strong> address, so the public URL on the Messaging tab must be one.
                    </p>
                    <p>
                        Telegram has <strong>no 24-hour window</strong> &mdash; you can reply to a chat at any time &mdash; and the bot writes to each
                        person in the language their Telegram app is set to.
                    </p>
                    <p>
                        <strong>Who is this?</strong> Telegram does not tell us a person's phone number, so the first message from a new chat is raised
                        under a temporary contact named after their Telegram profile, and the bot asks them to tap <strong>Share phone number</strong>.
                        If exactly one person <em>in the bot's company</em> has that number (phone or mobile), the chat is linked to them and its
                        tickets move to them. If nobody has it, or several people do, the temporary contact stays and nothing is guessed. Either way the
                        ticket's <strong>Audit</strong> window says what happened. Once a chat is linked to someone, sharing a number again never
                        changes who they are.
                    </p>

                    <h4>Microsoft Teams</h4>
                    <p>
                        Teams chats are one-to-one with the bot. You create the bot once in your Microsoft 365 tenant (Azure), then add a channel under
                        <strong>Settings &rarr; Messaging</strong> with provider <strong>Microsoft Teams</strong>. The form walks you through the steps.
                    </p>
                    <ol>
                        <li>In the <strong>Azure portal</strong> (portal.azure.com), open <strong>Microsoft Entra ID &rarr; App registrations &rarr; New registration</strong>.
                            Choose <strong>Accounts in this organizational directory only (Single tenant)</strong>. No redirect URI is needed.</li>
                        <li>Copy the <strong>Application (client) ID</strong> into <strong>Bot App ID</strong>, and the <strong>Directory (tenant) ID</strong> into <strong>Tenant ID</strong>.</li>
                        <li><strong>Certificates &amp; secrets &rarr; New client secret</strong>. Copy the secret's <strong>Value</strong> (not its ID) into <strong>App secret</strong>. Azure shows it once.</li>
                        <li>Create an <strong>Azure Bot</strong> resource: type of app <strong>Single Tenant</strong>, use the existing app registration (same App ID).
                            Set its <strong>Messaging endpoint</strong> to the webhook URL shown in the channel list, and enable the <strong>Microsoft Teams</strong> channel.</li>
                        <li>Save the channel, then click <strong>Download Teams app package</strong> on it. Upload the zip in the
                            <strong>Teams Admin Center &rarr; Manage apps</strong>. Allow it for the users who should be able to chat with the bot.</li>
                        <li><strong>Permissions:</strong> none. FreeITSM talks to the Bot Framework only, so do <strong>not</strong> add Microsoft Graph permissions.</li>
                    </ol>
                    <p class="help-note">
                        Teams delivers only to an <strong>https://</strong> address, so the public URL on the Messaging tab must be one. The same goes for images you send:
                        they are fetched from that address by Microsoft, so the path <code>/api/messaging/media.php</code> must be reachable from the internet.
                        Only people in <strong>your own Microsoft 365 organisation</strong> (the Tenant ID above) can open tickets through the bot.
                        Full walkthrough: the <a href="https://github.com/edmozley/freeitsm/wiki/Microsoft-Teams" target="_blank" rel="noopener">Microsoft Teams</a> wiki page.
                    </p>

                    <h4>Mattermost</h4>
                    <p>
                        Mattermost support works through a <strong>support channel</strong>. Customers post there, and each post opens a ticket.
                        Replies go <strong>in the thread</strong> under the customer's post, the same way Slack works, so the customer simply answers in the
                        thread and the conversation carries on. Anyone in the support channel can read the thread. Add a channel under
                        <strong>Settings &rarr; Messaging</strong> with provider <strong>Mattermost</strong>; the form lists the steps.
                    </p>
                    <ol>
                        <li>As a system admin, enable <strong>Bot Account Creation</strong> and <strong>Outgoing Webhooks</strong> in
                            <strong>System Console &rarr; Integrations</strong>.</li>
                        <li><strong>Integrations &rarr; Bot Accounts &rarr; Add Bot Account.</strong> Give it the <strong>Post All</strong> and <strong>Read</strong> permissions.
                            Copy its <strong>access token</strong> into <strong>Bot access token</strong>. Add the bot to the support channel.</li>
                        <li>Copy the support channel's <strong>ID</strong> (channel details, 26 characters) into <strong>Support channel ID</strong>, and the server address into <strong>Server address</strong>.</li>
                        <li><strong>Integrations &rarr; Outgoing Webhooks &rarr; Add.</strong> Choose the support channel, paste the <strong>webhook URL</strong> from the channel list as the callback URL,
                            and leave the trigger words empty so every post is sent.</li>
                        <li>Copy the webhook's <strong>token</strong> (Mattermost creates it) into <strong>Outgoing webhook token</strong>, then save and test the connection.</li>
                    </ol>
                    <p class="help-note">
                        Limits: one support channel per configuration. Files that customers post are not downloaded (the outgoing webhook does not
                        include them). Full guide: the <a href="https://github.com/edmozley/freeitsm/wiki/Mattermost" target="_blank" rel="noopener">Mattermost</a> wiki page.
                    </p>

                    <h4>Sending files</h4>
                    <p>
                        On a Telegram or WhatsApp ticket, <strong>Attach</strong> in the reply box sends a picture or document to the customer; anything
                        typed in the box goes with it as a caption. The file is checked like any other attachment and appears in the thread.
                    </p>
                    <p class="help-note">
                        The full Telegram guide is on the
                        <a href="https://github.com/edmozley/freeitsm/wiki/Telegram" target="_blank" rel="noopener">Telegram wiki page</a>.
                    </p>
                </div>

                <!-- Confidential tickets (discussion #62) -->
                <div class="help-section" id="confidential">
                    <div class="help-section-header">
                        <span class="help-section-num"><?php echo $showTenancyHelp ? 15 : 14; ?></span>
                        <div>
                            <h3>Confidential tickets</h3>
                            <p>Some tickets are nobody else's business: a health matter raised with HR, or a complaint about a manager. Mark them <strong>Confidential</strong> and they are kept from the requester's managers.</p>
                        </div>
                    </div>
                    <p>
                        Every ticket has a <strong>Sensitivity</strong> of <strong>Normal</strong> or <strong>Confidential</strong>, in the ticket properties
                        and on the new-ticket form. A confidential ticket shows a red <strong>Confidential</strong> marker in its properties bar, even with
                        the panel collapsed, and a padlock in the ticket list. <strong>The service desk sees confidential tickets exactly as before</strong>;
                        who on the desk can see a ticket is still decided by teams, departments and companies.
                    </p>
                    <p><strong>Tickets become confidential on their own</strong>, before anyone has read them, when:</p>
                    <ul>
                        <li>the person raising it turns on <strong>This is confidential</strong> in the self-service portal, or marks it later;</li>
                        <li>it arrives through a mailbox set to confidential (<strong>Settings &rarr; Mailboxes</strong>): use this for an HR mailbox;</li>
                        <li>it is in, or is moved into, a department set to confidential (<strong>Settings &rarr; Departments</strong>);</li>
                        <li>it is split from, or merged with, a confidential ticket.</li>
                    </ul>
                    <p class="help-note">
                        <strong>Nothing automatic ever makes a ticket Normal again.</strong> Moving a ticket out of a confidential department, or switching
                        the department's setting off, leaves its tickets confidential. Only a person choosing <strong>Normal</strong> on the ticket
                        lowers it, and the audit trail records who did. Requesters can make their ticket confidential, but never undo it.
                    </p>
                    <p>
                        <strong>Who has looked.</strong> Opening a ticket is recorded: the ticket's <strong>Audit</strong> window lists
                        who viewed it and how many times each day, service desk and portal alike (portal viewers are marked
                        <em>(self-service portal)</em>). The person who raised the ticket is shown the portal viewers only, on
                        the ticket itself, under <em>Who has seen this ticket</em>. Service-desk views are never shown to them.
                    </p>
                    <p>
                        Each automatic change is written to the ticket's audit trail with the reason, for example
                        <em>Confidential - arrived through the HR inbox mailbox</em>.
                    </p>
                    <p>
                        <strong>It stays inside FreeITSM.</strong> A confidential ticket is not sent to AI (the summary, Read it,
                        reply clean-up, Ask AI and the rest) unless <strong>Tickets &rarr; Settings &rarr; General &rarr; Confidential tickets and AI</strong>
                        allows it; a webhook, Slack or Teams post carries only its number and status; and escalating it to a tracker such as
                        Jira asks you to confirm first. A workflow never copies one into a tracker. A workflow's <strong>Send email</strong>
                        only reaches the requester or analysts, and a ticket synced to a calendar shows as its number and
                        <em>Confidential ticket</em>, never its subject.
                    </p>
                    <p>
                        <strong>What a manager sees of a confidential ticket</strong> is set under <strong>System &rarr; Managers</strong>:
                        nothing at all (the default), only that one exists, or everything. Managers are explained under
                        <a href="#user-management">User management</a>.
                    </p>
                </div>

                <!-- Case reports (GH #204) -->
                <div class="help-section" id="case-reports">
                    <div class="help-section-header">
                        <span class="help-section-num"><?php echo $showTenancyHelp ? 16 : 15; ?></span>
                        <div>
                            <h3><?php echo htmlspecialchars(t('tickets.help.case.heading')); ?></h3>
                            <p><?php echo t('tickets.help.case.intro'); ?></p>
                        </div>
                    </div>
                    <div class="help-steps">
                        <?php foreach (['step1', 'step2', 'step3', 'step4'] as $i => $k): ?>
                        <div class="help-step"><div class="help-step-num"><?php echo $i + 1; ?></div><div><?php echo t('tickets.help.case.' . $k); ?></div></div>
                        <?php endforeach; ?>
                    </div>
                    <p><?php echo t('tickets.help.case.contents'); ?></p>
                    <p><?php echo t('tickets.help.case.linked'); ?></p>
                    <p><?php echo t('tickets.help.case.layout'); ?></p>
                    <p><?php echo t('tickets.help.case.who'); ?></p>
                    <p><?php echo t('tickets.help.case.recorded'); ?></p>
                    <p class="help-note"><?php echo t('tickets.help.case.note'); ?></p>
                </div>

                <!-- The ticket workspace and the ticket table (PR #211, #212, #213) -->
                <div class="help-section" id="workspace">
                    <div class="help-section-header">
                        <span class="help-section-num"><?php echo $showTenancyHelp ? 17 : 16; ?></span>
                        <div>
                            <h3><?php echo htmlspecialchars(t('tickets.help.workspace.heading')); ?></h3>
                            <p><?php echo t('tickets.help.workspace.intro'); ?></p>
                        </div>
                    </div>
                    <h4><?php echo htmlspecialchars(t('tickets.help.workspace.ws_title')); ?></h4>
                    <?php foreach (['ws_what', 'ws_admin', 'ws_make', 'ws_own', 'ws_checklist', 'ws_tasks', 'ws_links', 'ws_work', 'ws_service', 'ws_open', 'ws_safe'] as $k): ?>
                    <p><?php echo t('tickets.help.workspace.' . $k); ?></p>
                    <?php endforeach; ?>
                    <h4><?php echo htmlspecialchars(t('tickets.help.workspace.tb_title')); ?></h4>
                    <?php foreach (['tb_what', 'tb_remember', 'tb_columns', 'tb_same', 'tb_export'] as $k): ?>
                    <p><?php echo t('tickets.help.workspace.' . $k); ?></p>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>

    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <script>
        // Scroll-spy: highlight active section in sidebar as user scrolls
        const helpMain = document.getElementById('helpMain');
        const navLinks = document.querySelectorAll('.help-nav-link');
        const sections = [];

        navLinks.forEach(link => {
            const id = link.dataset.section;
            const el = document.getElementById(id);
            if (el) sections.push({ id, el });
        });

        helpMain.addEventListener('scroll', function() {
            const scrollTop = helpMain.scrollTop;
            let current = sections[0]?.id;

            for (const s of sections) {
                if (s.el.offsetTop - 200 <= scrollTop) {
                    current = s.id;
                }
            }

            navLinks.forEach(link => {
                link.classList.toggle('active', link.dataset.section === current);
            });
        });

        // Scroll within the help container, not the page
        navLinks.forEach(link => {
            link.addEventListener('click', function(e) {
                e.preventDefault();
                const el = document.getElementById(this.dataset.section);
                if (el) {
                    const containerTop = helpMain.getBoundingClientRect().top;
                    const elTop = el.getBoundingClientRect().top;
                    helpMain.scrollTo({ top: helpMain.scrollTop + (elTop - containerTop) - 20, behavior: 'smooth' });
                }
                navLinks.forEach(l => l.classList.remove('active'));
                this.classList.add('active');
            });
        });
    </script>
    <script src="../assets/js/mobile.js?v=106"></script>
</body>
</html>
