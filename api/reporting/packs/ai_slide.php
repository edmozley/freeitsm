<?php
/**
 * Report Packs: ask AI what one slide should hold (Report-Pack-Slides-Design, stage 3).
 * POST {ask, criteria: {range, tenant}} -> {success, title, blocks: [{item, handler, opts, span, title}], commentary, tools}
 *
 * Returns a PLAN only - nothing is saved here. The designer puts the plan on the slide as one
 * undoable change, and saving goes through save.php and rpCleanDesign() like any other edit.
 * The figures the AI reads are worked out with the caller's own access (rpBlockData()); see
 * includes/report_packs/ai.php for what it may and may not read.
 *
 * Who may use it: anyone with Reporting; Reporting AI must be set up (Reporting -> Settings).
 * CSRF: a POST, checked by the central guard (includes/request_guard.php).
 *
 * @wiki Report-Pack-Slides-Developer-Guide
 */
session_start(['read_and_close' => true]);
require_once __DIR__ . '/../../../includes/report_packs/api_common.php';
require_once __DIR__ . '/../../../includes/report_packs/ai.php';

// Spends money on the AI provider: never on a GET, which a link on another site can send (csrf.php).
csrfRequireWriteMethod();
if (!isset($_SESSION['analyst_id'])) rpFail('Not authenticated', 401);
requireModuleAccessJson('reporting');

try {
    $conn = connectToDatabase();
    rpInitLocale($conn);
    $in = rpInput();
    $plan = rpAiPlanSlide($conn, (int)$_SESSION['analyst_id'],
        is_array($in['criteria'] ?? null) ? $in['criteria'] : [], (string)($in['ask'] ?? ''));
    rpOut(['success' => true] + $plan);
} catch (ServiceError $e) {
    rpFail($e->getMessage(), $e->kind === 'forbidden' ? 403 : 400);
} catch (Throwable $e) {
    // An AI provider that failed (a wrong key, a model that does not exist) says so in its own words.
    error_log('report packs ai_slide: ' . $e->getMessage());
    rpFail(t('reporting.packs.ai.failed', ['why' => mb_substr($e->getMessage(), 0, 300)]), 502);
}
