<?php
/**
 * Major incidents - one major incident (?id=N), or Declare (?new=1, which creates its ticket;
 * ?new=1&ticket_id=N declares on an existing ticket). Wiki Major-Incidents-Design, stage 1.
 *
 * Left: the summary, the meeting link, the timeline (and Add update). Right: its ticket, the
 * roles and who holds them, the criteria it met, Resolve and Stand down. Running it - roles,
 * summary, link, ending it - is for its manager or someone allowed to declare (can_run, from
 * MajorIncidentsService::get). Drawn by assets/js/major-incidents.js (MI_PAGE 'view').
 * Stage 3 adds the Communication card (the update interval, Service Status, War Room, stakeholders),
 * the due / overdue banner and the Update dialog (one update, the audiences ticked). Stage 4 adds
 * the Post-incident review card (a resolved major incident) and the review tick on Resolve. Stage 5
 * adds the Playbook card (its stages, the current stage's checklist, Next) and the playbook choice
 * when declaring.
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/i18n.php';
require_once '../includes/timezone.php';
require_once '../includes/theme.php';
require_once '../includes/rbac.php';
require_once '../includes/services/major_incidents.php';
I18n::initFromSession();
Tz::init();

requireModuleAccess('major-incidents');
$conn = connectToDatabase();
$ready = MajorIncidentsService::ready($conn);
$id = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;
$ticketId = isset($_GET['ticket_id']) && ctype_digit((string)$_GET['ticket_id']) ? (int)$_GET['ticket_id'] : 0;
$mayDeclare = $ready && MajorIncidentsService::canDeclare($conn, (int)$_SESSION['analyst_id']);
if (!$id && !$mayDeclare) { header('Location: ./'); exit; }
// Stage 6: Declare from a signal's suggestion (?new=1&suggestion=N) - on its ticket when it has one.
$suggestionId = isset($_GET['suggestion']) && ctype_digit((string)$_GET['suggestion']) ? (int)$_GET['suggestion'] : 0;
if (!$id && $suggestionId && $ready) {
    $sg = MajorIncidentsService::suggestion($conn, (int)$_SESSION['analyst_id'], $suggestionId);
    if ($sg && $sg['ticket'] && !$ticketId) $ticketId = (int)$sg['ticket']['id'];
    if (!$sg || $sg['status'] !== 'open') $suggestionId = 0;
}
// Recently viewed (entityVisit never throws): only a major incident this analyst may actually see.
if ($id > 0 && $ready && MajorIncidentsService::canSee($conn, (int)$_SESSION['analyst_id'], $id)) {
    require_once '../includes/recent_trail.php';
    entityVisit('major_incident', $id, $conn);
}

$current_page = 'list';
$path_prefix = '../';
$translationNamespaces = ['common', 'major-incidents'];
$L = function (string $k, array $p = []) { return htmlspecialchars(t('major-incidents.' . $k, $p)); };
$C = function (string $k) { return htmlspecialchars(t('common.' . $k)); };
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('major-incidents', $id ? MajorIncidentsService::reference($id) : t('major-incidents.declare.title'))); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/major-incidents.css?v=10">
    <link rel="stylesheet" href="../assets/css/mobile.css?v=219">
    <link rel="stylesheet" href="../assets/css/page-shell.css?v=1">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <script>window.MI_API = '../api/major-incidents/incidents.php'; window.MI_PAGE = 'view'; window.MI_BASE = <?php echo json_encode(BASE_URL); ?>;
        window.MI_ID = <?php echo $id; ?>; window.MI_TICKET_ID = <?php echo $ticketId; ?>; window.MI_SUGGESTION = <?php echo isset($suggestionId) ? (int)$suggestionId : 0; ?>;</script>
</head>
<body class="page-shell">
    <?php include 'includes/header.php'; ?>
    <div class="mi-wrap page-shell-main">
        <a class="mi-back" href="./">&larr; <?php echo $L('view.back'); ?></a>
<?php if (!$ready): ?>
        <div class="mi-empty"><?php echo $L('not_ready'); ?></div>
<?php elseif (!$id): ?>
        <?php /* Declare. From the module it creates the ticket; with ?ticket_id it declares on that ticket. */ ?>
        <section class="mi-card mi-card-form">
            <div class="mi-card-head"><h1><?php echo $L('declare.title'); ?></h1></div>
            <div class="mi-card-body">
            <form id="miDeclareForm" autocomplete="off">
                <p class="mi-dim" id="miDeclareIntro"><?php echo $L($ticketId ? 'declare.intro_ticket' : 'declare.intro_new'); ?></p>
                <div class="mi-grid">
                <?php if (!$ticketId): ?>
                    <div class="form-group mi-span2"><label for="miSubject"><?php echo $L('declare.subject'); ?></label><input type="text" id="miSubject" maxlength="255" autocomplete="off"></div>
                    <div class="form-group mi-span2"><label for="miDescription"><?php echo $L('declare.description'); ?></label><textarea id="miDescription" rows="3" maxlength="10000"></textarea></div>
                    <div class="form-group mi-span2"><label for="miReporter"><?php echo $L('declare.reporter'); ?></label><input type="email" id="miReporter" maxlength="255" autocomplete="off">
                        <div class="form-hint"><?php echo $L('declare.reporter_hint'); ?></div></div>
                <?php endif; ?>
                    <div class="form-group mi-span2"><label for="miSummary"><?php echo $L('declare.summary'); ?></label><textarea id="miSummary" rows="2" maxlength="1000"></textarea>
                        <div class="form-hint"><?php echo $L('declare.summary_hint'); ?></div></div>
                    <div class="form-group mi-span2" id="miPlaybookGroup" hidden><label for="miPlaybook"><?php echo $L('playbook.choose'); ?></label><select id="miPlaybook"></select>
                        <div class="form-hint" id="miPlaybookHint"><?php echo $L('playbook.choose_hint'); ?></div></div>
                    <fieldset class="mi-criteria mi-span2"><legend><?php echo $L('declare.criteria'); ?></legend><div id="miCriteriaPick"></div></fieldset>
                    <div class="form-group"><label for="miManager"><?php echo $L('declare.manager'); ?></label><select id="miManager"></select></div>
                    <div class="form-group"><label for="miBridge"><?php echo $L('declare.bridge'); ?></label><input type="url" id="miBridge" maxlength="500" placeholder="https://" autocomplete="off">
                        <div class="form-hint"><?php echo $L('declare.bridge_hint'); ?></div></div>
                </div>
                <div class="mi-error" id="miError" hidden></div>
                <div class="mi-actions">
                    <button type="submit" class="btn mi-btn-declare" id="miDeclareBtn"><?php echo $L('declare.button'); ?></button>
                    <a class="btn btn-secondary" href="./"><?php echo $C('cancel'); ?></a>
                </div>
            </form>
            </div>
        </section>
<?php else: ?>
        <div class="mi-view" id="miView" hidden>
            <div class="mi-main">
                <div class="mi-due" id="miDueBanner" role="status" hidden></div>
                <section class="mi-card mi-card-form">
                    <div class="mi-card-head"><h1 id="miTitle"></h1><span id="miStatusPill"></span><span class="mi-dim mi-clock" id="miClock"></span></div>
                    <div class="mi-card-body">
                        <div id="miEnded"></div>
                        <div class="mi-field"><div class="mi-label"><?php echo $L('view.summary'); ?></div><div id="miSummaryOut"></div></div>
                        <div class="mi-field"><div class="mi-label"><?php echo $L('view.bridge'); ?></div><div id="miBridgeOut"></div></div>
                    </div>
                </section>
                <section class="mi-card" id="miStageCard" hidden>
                    <div class="mi-card-title"><h2><?php echo $L('playbook.title'); ?>: <span id="miPbName"></span></h2>
                        <button type="button" class="btn btn-primary" id="miNextStage" hidden><?php echo $L('playbook.next'); ?></button></div>
                    <div id="miStage"></div>
                </section>
                <section class="mi-card" id="miReviewCard" hidden>
                    <h2><?php echo $L('review.title'); ?></h2>
                    <div id="miReview"></div>
                </section>
                <section class="mi-card" id="miChildrenCard">
                    <div class="mi-card-title"><h2><?php echo $L('view.children'); ?> <span class="mi-count" id="miChildCount"></span></h2>
                        <div class="mi-actions mi-actions-inline" id="miChildActions" hidden>
                            <button type="button" class="btn btn-secondary" id="miMessageBtn"><?php echo $L('view.message'); ?></button>
                            <button type="button" class="btn btn-primary" id="miAddChildBtn"><?php echo $L('view.children_add'); ?></button>
                        </div></div>
                    <p class="mi-dim"><?php echo $L('view.children_hint'); ?></p>
                    <div id="miChildren"></div>
                    <div id="miSuggestions"></div>
                </section>
                <section class="mi-card">
                    <h2><?php echo $L('view.timeline'); ?></h2>
                    <form class="mi-update" id="miUpdateForm" hidden>
                        <textarea id="miUpdateText" rows="2" maxlength="1000" placeholder="<?php echo $L('view.update_ph'); ?>" aria-label="<?php echo $L('view.update_ph'); ?>"></textarea>
                        <button type="submit" class="btn btn-secondary"><?php echo $L('view.add'); ?></button>
                    </form>
                    <ol class="mi-timeline" id="miTimeline"></ol>
                </section>
            </div>
            <aside class="mi-side">
                <section class="mi-card" id="miTicketCard"></section>
                <section class="mi-card" id="miCommsCard">
                    <div class="mi-card-title"><h2><?php echo $L('comms.title'); ?></h2>
                        <button type="button" class="btn btn-primary" id="miSendBtn" hidden><?php echo $L('comms.send'); ?></button></div>
                    <div id="miComms"></div>
                </section>
                <section class="mi-card"><h2><?php echo $L('view.roles'); ?></h2><div id="miRoles"></div></section>
                <section class="mi-card"><h2><?php echo $L('view.criteria'); ?></h2><ul class="mi-criteria-met" id="miCriteriaMet"></ul></section>
                <section class="mi-card" id="miEndCard" hidden>
                    <h2><?php echo $L('view.end'); ?></h2>
                    <p class="mi-dim"><?php echo $L('view.end_hint'); ?></p>
                    <div class="mi-actions">
                        <button type="button" class="btn btn-primary" id="miResolveBtn"><?php echo $L('view.resolve'); ?></button>
                        <button type="button" class="btn btn-secondary" id="miStandDownBtn"><?php echo $L('view.stand_down'); ?></button>
                    </div>
                </section>
            </aside>
        </div>

        <!-- Summary / meeting link -->
        <div class="modal" id="miDetailsModal" aria-hidden="true">
            <div class="modal-content mi-modal">
                <div class="modal-header"><?php echo $L('view.edit_details'); ?></div>
                <div class="modal-body">
                    <div class="form-group"><label for="mdSummary"><?php echo $L('declare.summary'); ?></label><textarea id="mdSummary" rows="3" maxlength="1000"></textarea></div>
                    <div class="form-group"><label for="mdBridge"><?php echo $L('declare.bridge'); ?></label><input type="url" id="mdBridge" maxlength="500" placeholder="https://" autocomplete="off">
                        <p class="mi-set-hint"><?php echo $L('declare.bridge_hint'); ?></p></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-mi-close="miDetailsModal"><?php echo $C('cancel'); ?></button>
                    <button type="button" class="btn btn-primary" id="mdSave"><?php echo $C('save'); ?></button>
                </div>
            </div>
        </div>

        <!-- Stage 2: link child tickets -->
        <div class="modal" id="miChildrenModal" aria-hidden="true">
            <div class="modal-content mi-modal">
                <div class="modal-header"><?php echo $L('view.children_add_title'); ?></div>
                <div class="modal-body">
                    <div class="form-group"><input type="search" id="mkSearch" autocomplete="off" placeholder="<?php echo $L('view.children_search_ph'); ?>" aria-label="<?php echo $L('view.children_search_ph'); ?>"></div>
                    <p class="mi-set-hint"><?php echo $L('view.children_pick_hint'); ?></p>
                    <div class="mi-pick-list" id="mkList"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-mi-close="miChildrenModal"><?php echo $C('cancel'); ?></button>
                    <button type="button" class="btn btn-primary" id="mkLink"><?php echo $L('view.children_link'); ?></button>
                </div>
            </div>
        </div>

        <!-- Stage 2: one update to everyone affected -->
        <div class="modal" id="miMessageModal" aria-hidden="true">
            <div class="modal-content mi-modal">
                <div class="modal-header"><?php echo $L('view.message_title'); ?></div>
                <div class="modal-body">
                    <p class="mi-set-hint"><?php echo $L('view.message_hint'); ?></p>
                    <div class="form-group"><textarea id="mmText" rows="5" maxlength="5000" placeholder="<?php echo $L('view.message_ph'); ?>" aria-label="<?php echo $L('view.message_ph'); ?>"></textarea></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-mi-close="miMessageModal"><?php echo $C('cancel'); ?></button>
                    <button type="button" class="btn btn-primary" id="mmSend"><?php echo $L('view.message_send'); ?></button>
                </div>
            </div>
        </div>

        <!-- Stage 3: one update, several audiences -->
        <div class="modal" id="miSendModal" aria-hidden="true">
            <div class="modal-content mi-modal">
                <div class="modal-header"><?php echo $L('comms.send_title'); ?></div>
                <div class="modal-body">
                    <p class="mi-set-hint"><?php echo $L('comms.send_hint'); ?></p>
                    <div class="form-group"><textarea id="msText" rows="5" maxlength="5000" placeholder="<?php echo $L('comms.message_ph'); ?>" aria-label="<?php echo $L('comms.message_ph'); ?>"></textarea></div>
                    <div class="mi-audiences" id="msAudiences"></div>
                    <p class="mi-set-hint"><?php echo $L('comms.aud_workflow_hint'); ?></p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-mi-close="miSendModal"><?php echo $C('cancel'); ?></button>
                    <button type="button" class="btn btn-primary" id="msSend"><?php echo $L('view.message_send'); ?></button>
                </div>
            </div>
        </div>

        <!-- Stage 3: a new Service Status incident -->
        <div class="modal" id="miStatusModal" aria-hidden="true">
            <div class="modal-content mi-modal">
                <div class="modal-header"><?php echo $L('comms.status_open_title'); ?></div>
                <div class="modal-body">
                    <p class="mi-set-hint"><?php echo $L('comms.status_open_hint'); ?></p>
                    <div class="form-group"><label for="ssTitle"><?php echo $L('comms.status_title'); ?></label><input type="text" id="ssTitle" maxlength="255" autocomplete="off"></div>
                    <div class="form-group"><label><?php echo $L('comms.status_services'); ?></label><div id="ssServices"></div>
                        <button type="button" class="btn btn-secondary btn-sm" id="ssAddService"><?php echo $L('comms.status_add_service'); ?></button></div>
                    <div class="form-group"><label for="ssMessage"><?php echo $L('comms.status_message'); ?></label><textarea id="ssMessage" rows="3" maxlength="5000"></textarea>
                        <p class="mi-set-hint"><?php echo $L('comms.status_message_hint'); ?></p></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-mi-close="miStatusModal"><?php echo $C('cancel'); ?></button>
                    <button type="button" class="btn btn-primary" id="ssSave"><?php echo $C('save'); ?></button>
                </div>
            </div>
        </div>

        <!-- Stage 3: link an existing Service Status incident, or a War Room channel (one dialog, two lists) -->
        <div class="modal" id="miPickModal" aria-hidden="true">
            <div class="modal-content mi-modal">
                <div class="modal-header" id="mpTitle"></div>
                <div class="modal-body">
                    <p class="mi-set-hint" id="mpHint"></p>
                    <div class="form-group"><select id="mpSelect" aria-labelledby="mpTitle"></select></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-mi-close="miPickModal"><?php echo $C('cancel'); ?></button>
                    <button type="button" class="btn btn-primary" id="mpSave"><?php echo $L('comms.status_link'); ?></button>
                </div>
            </div>
        </div>

        <!-- Stage 3: stakeholders -->
        <div class="modal" id="miStakeModal" aria-hidden="true">
            <div class="modal-content mi-modal">
                <div class="modal-header"><?php echo $L('comms.stakeholders'); ?></div>
                <div class="modal-body">
                    <p class="mi-set-hint"><?php echo $L('comms.stakeholders_hint'); ?></p>
                    <div class="form-group"><textarea id="mshEmails" rows="6" maxlength="2000" aria-label="<?php echo $L('comms.stakeholders'); ?>"></textarea></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-mi-close="miStakeModal"><?php echo $C('cancel'); ?></button>
                    <button type="button" class="btn btn-primary" id="mshSave"><?php echo $C('save'); ?></button>
                </div>
            </div>
        </div>

        <!-- Resolve / Stand down -->
        <div class="modal" id="miCloseModal" aria-hidden="true">
            <div class="modal-content mi-modal">
                <div class="modal-header" id="mcTitle"></div>
                <div class="modal-body">
                    <p class="mi-set-hint" id="mcHint"></p>
                    <div class="form-group"><label for="mcNote" id="mcNoteLabel"></label><textarea id="mcNote" rows="3" maxlength="1000"></textarea></div>
                    <label class="mi-check" id="mcChildrenRow" hidden><input type="checkbox" id="mcChildren" checked> <span id="mcChildrenLabel"></span></label>
                    <?php /* GH #653: on Resolve only - record Service restored on the ticket (edit, confirm or skip). */ ?>
                    <div class="mi-restored" id="mcRestoredRow" hidden>
                        <label class="mi-check"><input type="checkbox" id="mcRestored" checked> <span id="mcRestoredLabel"></span></label>
                        <input type="datetime-local" id="mcRestoredAt" aria-labelledby="mcRestoredLabel">
                    </div>
                    <label class="mi-check" id="mcStatusRow" hidden><input type="checkbox" id="mcStatus" checked> <span id="mcStatusLabel"></span></label>
                    <label class="mi-check" id="mcReviewRow" hidden><input type="checkbox" id="mcReview"> <span><?php echo $L('review.resolve_start'); ?></span></label>
                    <p class="mi-set-hint" id="mcReviewRequired" hidden></p>
                    <p class="mi-set-hint" id="mcChildrenAlways" hidden></p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-mi-close="miCloseModal"><?php echo $C('cancel'); ?></button>
                    <button type="button" class="btn btn-primary" id="mcSave"></button>
                </div>
            </div>
        </div>
<?php endif; ?>
    </div>
<?php if ($ready): ?>
    <script src="../assets/js/major-incidents.js?v=7"></script>
<?php endif; ?>
    <script src="../assets/js/mobile.js?v=103"></script>
</body>
</html>
