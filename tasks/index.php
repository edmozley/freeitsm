<?php
/**
 * Tasks Module — Kanban Board & List View
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/i18n.php';
require_once '../includes/theme.php';
require_once '../includes/timezone.php';
requireModuleAccess('tasks');

// How this analyst likes a task to open: the side panel, or a large window.
// Read here and published to the page, the same way the theme and timezone are
// — tasks.js must not have to fetch a preference before it can open anything.
$taskDetailView = 'panel';
// And, WITHIN the large window, whether the sections are laid out as two
// columns (as they always have been) or split across tabs. A task now carries
// enough — fields, involved people, tags, description, repeats, links,
// subtasks, time, comments, documents — that one scroll is a long way for
// somebody who only wants the comments. Offered as a choice rather than
// swapped, because a long page is genuinely better when you want to read the
// whole thing at once.
$taskModalLayout = 'columns';

// And how this analyst likes the board itself: the board or the list, showing
// their own work or everybody's (GH #131). Both used to reset on every page
// load, so choosing "All tasks" and refreshing put you back on your own board
// — the one thing on this page that did not remember, while the detail panel,
// the card fields and both settings on the tasks calendar all did.
//
// 🔑 ONLY THESE TWO. The team and analyst dropdowns, the tag filter and the
// search box are deliberately NOT remembered. A filter is how you like to look
// at things; a search is a question you asked once (discussion #96, and the
// same reasoning as the saved views in data-table.js). Persisting a narrow one
// is also how somebody opens Tasks tomorrow to an EMPTY BOARD and concludes
// their tasks have been deleted — and a stored analyst id can outlive the
// analyst. Board/list and my/all cannot do either: neither can hide a task
// that is there, beyond the ordinary meaning of the button you pressed.
$taskView   = 'board';
$taskFilter = 'my';
$taskBoardGroup = 'status';
$taskHideDoneSubtasks = false;
try {
    $__p = connectToDatabase()->prepare(
        "SELECT preference_key, preference_value FROM user_preferences
         WHERE analyst_id = ? AND preference_key IN
               ('tasks_detail_view', 'tasks_modal_layout', 'tasks_view', 'tasks_filter', 'tasks_board_group',
                'tasks_hide_done_subtasks')"
    );
    $__p->execute([(int) ($_SESSION['analyst_id'] ?? 0)]);
    foreach ($__p->fetchAll(PDO::FETCH_KEY_PAIR) as $__k => $__v) {
        if ($__k === 'tasks_detail_view'  && $__v === 'modal') { $taskDetailView  = 'modal'; }
        if ($__k === 'tasks_modal_layout' && $__v === 'tabs')  { $taskModalLayout = 'tabs'; }
        // Whitelisted rather than trusted: the column is free text, and an
        // unrecognised value must land on the default rather than on a view
        // that does not exist and renders as a blank page.
        if ($__k === 'tasks_view'   && $__v === 'list') { $taskView   = 'list'; }
        if ($__k === 'tasks_filter' && $__v === 'all')  { $taskFilter = 'all'; }
        // Board columns by status (default) or by analyst (2.10.0). No schema
        // change: a user_preferences row, like the board/list choice above.
        if ($__k === 'tasks_board_group' && $__v === 'analyst') { $taskBoardGroup = 'analyst'; }
        // System -> Preferences: stop listing subtasks under a card once all are done.
        if ($__k === 'tasks_hide_done_subtasks' && $__v === 'on') { $taskHideDoneSubtasks = true; }
    }
} catch (Throwable $e) {
    // Un-migrated install, or no preferences row: the side panel, as before.
}
// Projects (3.2.0): may this analyst open Projects? Decides whether the task
// window offers a Project picker or just names the project.
$taskCanProjects = false;
try {
    $__mods = getAnalystAllowedModules(connectToDatabase(), (int) ($_SESSION['analyst_id'] ?? 0));
    $taskCanProjects = $__mods === null || in_array('projects', $__mods, true);
} catch (Throwable $e) { /* leave it off */ }
I18n::initFromSession();
Tz::init();

$current_page = 'board';
$path_prefix = '../';
$translationNamespaces = ['common', 'tasks'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('tasks')); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=27">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=79">
    <link rel="stylesheet" href="../assets/css/tasks.css?v=39">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=3"></script>
    <link rel="stylesheet" href="../assets/css/record-preview.css?v=1">
    <script src="../assets/js/record-preview.js?v=1"></script>
    <script src="../assets/js/tinymce/tinymce.min.js"></script>
    <link rel="stylesheet" href="../assets/css/mobile.css?v=193">
</head>
<body data-analyst-id="<?php echo $_SESSION['analyst_id'] ?? ''; ?>">
    <?php include 'includes/header.php'; ?>

    <?php /* `--views` marks the ONE page whose sidebar carries the board/list
             switch. mobile.css brings that switch back on a phone (#1499), and
             the marker keeps it off the Calendar, Table and Timeline pages,
             whose sidebars carry different things and must stay as they are.
             No desktop rule uses either new class. */ ?>
    <div class="tasks-container tasks-container--views">
        <!-- Sidebar -->
        <div class="tasks-sidebar">
            <div class="sidebar-section">
                <div class="sidebar-label"><?php echo htmlspecialchars(t('tasks.sidebar.search')); ?></div>
                <div class="search-box">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                    <input type="text" id="taskSearch" class="search-input" placeholder="<?php echo htmlspecialchars(t('tasks.search.placeholder')); ?>" oninput="setSearch(this.value)" autocomplete="off">
                    <button type="button" class="search-clear" id="searchClear" onclick="clearSearch()" title="<?php echo htmlspecialchars(t('tasks.search.clear')); ?>">&times;</button>
                </div>
            </div>

            <div class="sidebar-section sidebar-section--view">
                <div class="sidebar-label"><?php echo htmlspecialchars(t('tasks.sidebar.view')); ?></div>
                <div class="view-toggle">
                    <button class="view-btn<?php echo $taskView === 'board' ? ' active' : ''; ?>" data-view="board" onclick="switchView('board')">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7"></rect><rect x="14" y="3" width="7" height="7"></rect><rect x="3" y="14" width="7" height="7"></rect><rect x="14" y="14" width="7" height="7"></rect></svg>
                        <?php echo htmlspecialchars(t('tasks.view.board')); ?>
                    </button>
                    <button class="view-btn<?php echo $taskView === 'list' ? ' active' : ''; ?>" data-view="list" onclick="switchView('list')">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="8" y1="6" x2="21" y2="6"></line><line x1="8" y1="12" x2="21" y2="12"></line><line x1="8" y1="18" x2="21" y2="18"></line><line x1="3" y1="6" x2="3.01" y2="6"></line><line x1="3" y1="12" x2="3.01" y2="12"></line><line x1="3" y1="18" x2="3.01" y2="18"></line></svg>
                        <?php echo htmlspecialchars(t('tasks.view.list')); ?>
                    </button>
                </div>
            </div>

            <?php /* Board columns by status or by analyst (2.10.0). Built exactly like
                     the View section above (same label, same .view-toggle / .view-btn) so
                     it reads as the same kind of control. Board view only - switchView()
                     hides the section in the list. */ ?>
            <div class="sidebar-section sidebar-section--view" id="boardGroupSection"<?php echo $taskView === 'list' ? ' style="display:none"' : ''; ?>>
                <div class="sidebar-label"><?php echo htmlspecialchars(t('tasks.board.group_label')); ?></div>
                <div class="view-toggle" id="boardGroupToggle">
                    <button class="view-btn<?php echo $taskBoardGroup === 'status' ? ' active' : ''; ?>" data-group="status" onclick="switchBoardGroup('status')"><?php echo htmlspecialchars(t('tasks.board.group_status')); ?></button>
                    <button class="view-btn<?php echo $taskBoardGroup === 'analyst' ? ' active' : ''; ?>" data-group="analyst" onclick="switchBoardGroup('analyst')"><?php echo htmlspecialchars(t('tasks.board.group_analyst')); ?></button>
                </div>
            </div>

            <div class="sidebar-section">
                <div class="sidebar-label"><?php echo htmlspecialchars(t('tasks.sidebar.filter')); ?></div>
                <button class="filter-btn<?php echo $taskFilter === 'my' ? ' active' : ''; ?>" data-filter="my" onclick="setFilter('my')">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg>
                    <?php echo htmlspecialchars(t('tasks.filter.my')); ?>
                </button>
                <button class="filter-btn<?php echo $taskFilter === 'all' ? ' active' : ''; ?>" data-filter="all" onclick="setFilter('all')">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
                    <?php echo htmlspecialchars(t('tasks.filter.all')); ?>
                </button>
            </div>

            <div class="sidebar-section">
                <div class="sidebar-label"><?php echo htmlspecialchars(t('tasks.sidebar.team')); ?></div>
                <select id="teamFilter" class="sidebar-select" onchange="setTeamFilter(this.value)">
                    <option value=""><?php echo htmlspecialchars(t('tasks.filter.all_teams')); ?></option>
                </select>
            </div>

            <div class="sidebar-section">
                <div class="sidebar-label"><?php echo htmlspecialchars(t('tasks.sidebar.analyst')); ?></div>
                <select id="analystFilter" class="sidebar-select" onchange="setAnalystFilter(this.value)">
                    <option value=""><?php echo htmlspecialchars(t('tasks.filter.all_analysts')); ?></option>
                </select>
            </div>

            <!-- Projects (3.2.0): shown only when a task here belongs to a project. -->
            <div class="sidebar-section" id="projectFilterSection" style="display:none;">
                <div class="sidebar-label"><?php echo htmlspecialchars(t('tasks.sidebar.project')); ?></div>
                <select id="projectFilter" class="sidebar-select" onchange="setProjectFilter(this.value)">
                    <option value=""><?php echo htmlspecialchars(t('tasks.filter.all_projects')); ?></option>
                </select>
            </div>

            <!-- Contractors (3.3.0): shown only when a task here is with a supplier. -->
            <div class="sidebar-section" id="contractorFilterSection" style="display:none;">
                <div class="sidebar-label"><?php echo htmlspecialchars(t('tasks.sidebar.contractor')); ?></div>
                <select id="contractorFilter" class="sidebar-select" onchange="setContractorFilter(this.value)">
                    <option value=""><?php echo htmlspecialchars(t('tasks.filter.all_contractors')); ?></option>
                </select>
            </div>

            <div class="sidebar-section" id="tagFilterSection" style="display:none;">
                <div class="sidebar-label"><?php echo htmlspecialchars(t('tasks.sidebar.tag')); ?></div>
                <select id="tagFilter" class="sidebar-select" onchange="setTagFilter(this.value)">
                    <option value=""><?php echo htmlspecialchars(t('tasks.filter.all_tags')); ?></option>
                </select>
            </div>
        </div>

        <!-- Main content -->
        <div class="tasks-main">
            <!-- Board view — one column per status, generated by tasks.js.
                 Which of the two panes starts visible is decided HERE rather
                 than by tasks.js on load: a list-view analyst would otherwise
                 see the board painted and then swapped out from under them. -->
            <div id="boardView" class="board-view"<?php echo $taskView === 'board' ? '' : ' style="display:none;"'; ?>></div>

            <!-- List view -->
            <div id="listView" class="list-view"<?php echo $taskView === 'list' ? '' : ' style="display:none;"'; ?>>
                <table class="task-table">
                    <thead>
                        <tr>
                            <th class="sortable" data-sort="title" onclick="sortList('title')"><?php echo htmlspecialchars(t('tasks.list.col_title')); ?></th>
                            <th class="sortable" data-sort="status" onclick="sortList('status')"><?php echo htmlspecialchars(t('tasks.list.col_status')); ?></th>
                            <th class="sortable" data-sort="priority" onclick="sortList('priority')"><?php echo htmlspecialchars(t('tasks.list.col_priority')); ?></th>
                            <th class="sortable" data-sort="analyst_name" onclick="sortList('analyst_name')"><?php echo htmlspecialchars(t('tasks.list.col_assignee')); ?></th>
                            <th class="sortable" data-sort="team_name" onclick="sortList('team_name')"><?php echo htmlspecialchars(t('tasks.list.col_team')); ?></th>
                            <th class="sortable" data-sort="due_date" onclick="sortList('due_date')"><?php echo htmlspecialchars(t('tasks.list.col_due')); ?></th>
                            <th><?php echo htmlspecialchars(t('tasks.list.col_subtasks')); ?></th>
                        </tr>
                    </thead>
                    <tbody id="listTableBody"></tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Detail panel overlay -->
    <div class="detail-overlay" id="detailOverlay" onclick="closeDetailPanel()"></div>

    <!-- Detail panel -->
    <div class="detail-panel" id="detailPanel">
        <div class="detail-panel-header">
            <h3><?php echo htmlspecialchars(t('tasks.detail.heading')); ?></h3>
            <div class="detail-panel-actions">
                <!-- Switches between the side panel and the large window, and
                     remembers the choice. The setting also lives in System →
                     Preferences, but nobody finds a setting they do not know
                     exists — this is the same choice, offered at the moment you
                     are wishing for it. Icon and tooltip are set per state by
                     paintViewToggle(). -->
                <button class="btn-icon" id="detailViewToggle" onclick="toggleTaskView()" title="">
                    <svg id="detailViewToggleIcon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"></svg>
                </button>
                <!-- Columns or tabs, WITHIN the large window. Hidden entirely in
                     the side panel, because there is nothing there it could
                     apply to — a control that is present but does nothing is
                     worse than one that is absent. Same reasoning as the button
                     above: the choice is offered where you are wishing for it. -->
                <button class="btn-icon" id="detailLayoutToggle" onclick="toggleModalLayout()" title="" style="display:none;">
                    <svg id="detailLayoutToggleIcon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"></svg>
                </button>
                <button class="btn-icon" onclick="deleteCurrentTask()" title="<?php echo htmlspecialchars(t('tasks.detail.delete')); ?>">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
                </button>
                <button class="btn-icon" onclick="closeDetailPanel()" title="<?php echo htmlspecialchars(t('tasks.detail.close')); ?>">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
                </button>
            </div>
        </div>
        <div class="detail-panel-body" id="detailPanelBody">
            <!-- Populated by JS -->
        </div>
    </div>

    <!-- Card right-click context menu -->
    <div class="ctx-menu" id="ctxMenu">
        <div class="ctx-item" data-action="open">
            <span class="ctx-item-label"><?php echo htmlspecialchars(t('tasks.context.open')); ?></span>
        </div>
        <div class="ctx-item" data-action="assign-me">
            <span class="ctx-item-label"><?php echo htmlspecialchars(t('tasks.context.assign_me')); ?></span>
        </div>
        <div class="ctx-sep"></div>
        <div class="ctx-item ctx-has-sub" data-action="analyst">
            <span class="ctx-item-label"><?php echo htmlspecialchars(t('tasks.context.assign_analyst')); ?></span>
            <span class="ctx-arrow">&rsaquo;</span>
            <div class="ctx-submenu" id="ctxAnalyst"></div>
        </div>
        <div class="ctx-item ctx-has-sub" data-action="team">
            <span class="ctx-item-label"><?php echo htmlspecialchars(t('tasks.context.assign_team')); ?></span>
            <span class="ctx-arrow">&rsaquo;</span>
            <div class="ctx-submenu" id="ctxTeam"></div>
        </div>
        <div class="ctx-item ctx-has-sub" data-action="status">
            <span class="ctx-item-label"><?php echo htmlspecialchars(t('tasks.context.change_status')); ?></span>
            <span class="ctx-arrow">&rsaquo;</span>
            <div class="ctx-submenu" id="ctxStatus"></div>
        </div>
        <div class="ctx-item ctx-has-sub" data-action="priority">
            <span class="ctx-item-label"><?php echo htmlspecialchars(t('tasks.context.change_priority')); ?></span>
            <span class="ctx-arrow">&rsaquo;</span>
            <div class="ctx-submenu" id="ctxPriority"></div>
        </div>
        <div class="ctx-item ctx-has-sub" data-action="due">
            <span class="ctx-item-label"><?php echo htmlspecialchars(t('tasks.context.due_date')); ?></span>
            <span class="ctx-arrow">&rsaquo;</span>
            <div class="ctx-submenu" id="ctxDue"></div>
        </div>
        <?php /* Move to company. Hidden at N=1 and never rendered on a
                 single-company install, so nothing changes for anyone who does
                 not use companies. The menu module fills and unhides it. */ ?>
        <div class="ctx-item ctx-has-sub" data-action="company" id="ctxCompanyParent" style="display:none;">
            <span class="ctx-item-label"><?php echo htmlspecialchars(t('tasks.context.move_company')); ?></span>
            <span class="ctx-arrow">&rsaquo;</span>
            <div class="ctx-submenu" id="ctxCompany"></div>
        </div>
        <div class="ctx-sep"></div>
        <!-- Label flips between Mark complete and Reopen, set per task in
             buildSubmenus() from the status's is_closed FLAG — never by comparing
             the status name to the English word "Done", which any installation is
             free to rename. -->
        <div class="ctx-item" data-action="complete">
            <span class="ctx-item-label" id="ctxCompleteLabel"><?php echo htmlspecialchars(t('tasks.context.mark_complete')); ?></span>
        </div>
        <div class="ctx-item" data-action="logtime" id="ctxLogTime">
            <span class="ctx-item-label"><?php echo htmlspecialchars(t('tasks.context.log_time')); ?></span>
        </div>
        <div class="ctx-item" data-action="subtask">
            <span class="ctx-item-label"><?php echo htmlspecialchars(t('tasks.context.create_subtask')); ?></span>
        </div>
        <?php /* Repeats (#94). Hidden for a subtask by the menu's own code — the
                 series belongs to the piece of work, not a step inside it, and the
                 API refuses it too. */ ?>
        <div class="ctx-item" data-action="repeat" id="ctxRepeat">
            <span class="ctx-item-label"><?php echo htmlspecialchars(t('tasks.context.set_repeat')); ?></span>
        </div>
        <div class="ctx-sep"></div>
        <div class="ctx-item" data-action="copylink">
            <span class="ctx-item-label"><?php echo htmlspecialchars(t('tasks.context.copy_link')); ?></span>
        </div>
        <div class="ctx-item ctx-danger" data-action="delete">
            <span class="ctx-item-label"><?php echo htmlspecialchars(t('tasks.context.delete')); ?></span>
        </div>
    </div>

    <!-- Toast -->
    <script>window.API_BASE = '../api/tasks/';
    window.APP_BASE = '<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>';
    window.TASK_DETAIL_VIEW = <?php echo json_encode($taskDetailView); ?>;
    window.TASK_MODAL_LAYOUT = <?php echo json_encode($taskModalLayout); ?>;
    window.TASK_VIEW = <?php echo json_encode($taskView); ?>;
    window.TASK_BOARD_GROUP = <?php echo json_encode($taskBoardGroup); ?>;
    window.TASK_HIDE_DONE_SUBTASKS = <?php echo json_encode($taskHideDoneSubtasks); ?>;
    window.TASK_FILTER = <?php echo json_encode($taskFilter); ?>;
    window.TASK_CAN_PROJECTS = <?php echo json_encode($taskCanProjects); ?>;</script>
    <script src="../assets/js/tasks-priority.js?v=1"></script>
    <script src="../assets/js/tasks-ctx-menu.js?v=4"></script>
    <script src="../assets/js/safe-html.js?v=1"></script>
    <script src="../assets/js/tasks.js?v=50"></script>
    <script src="../assets/js/mobile.js?v=78"></script>
</body>
</html>
