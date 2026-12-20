<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Checklists on changes (GH #558) - attach a Checklists template to a change, answer every
 * step Done / Failed / N/A, the completion rule behind Settings -> Approvals, and a standard
 * change template that hands its checklist to every change raised from it.
 *
 *   php tests/change-checklists.php
 *
 * Runs against the database in config.php - point it at a TEST install
 * (FREEITSM_TEST_DATABASE). Everything it creates is named ZZ and is removed in the finally
 * block, whatever happens; the one setting it switches is put back. Every refusal is paired
 * with a positive control, so a rule that refused everything could not pass for a working one.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/changes.php';
require_once __DIR__ . '/../includes/services/checklists.php';
require_once __DIR__ . '/../includes/changes/approvals.php';
require_once __DIR__ . '/../includes/changes/templates.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}
/** The ServiceError code a call throws, or 'none'. */
$code = function (callable $fn): string {
    try { $fn(); return 'none'; } catch (ServiceError $e) { return $e->errorCode ?? $e->getMessage(); }
};

$conn = connectToDatabase();
if (!ChecklistsService::changeChecklistsReady($conn)) { echo "Run Database Verification first (change_checklist_steps).\n"; exit(1); }

$saved = null;
$setRequired = function (string $v) use ($conn, &$saved) {
    if ($saved === null) {
        $s = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'change_checklist_require_answers'");
        $s->execute();
        $saved = ['v' => $s->fetchColumn()];
    }
    $conn->prepare("DELETE FROM system_settings WHERE setting_key = 'change_checklist_require_answers'")->execute();
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('change_checklist_require_answers', ?)")->execute([$v]);
    changeApprovalSettings($conn, true);
};

$people = $conn->query("SELECT id FROM analysts WHERE is_active = 1 ORDER BY id LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
if (count($people) < 2) { echo "Needs two active analysts.\n"; exit(1); }
[$a1, $a2] = array_map('intval', $people);
$ctx1 = new ActorContext($a1, null, 'ui', 'en', 'ZZ test 1');

$made = ['changes' => [], 'chk' => [], 'tpl' => []];
echo "\nChecklists on changes (#558)\n" . str_repeat('=', 70) . "\n";

try {
    // A Checklists template: two mandatory steps and one optional.
    $conn->prepare("INSERT INTO checklist_templates (title, scope, is_active, created_datetime) VALUES ('ZZ Server patch', 'both', 1, UTC_TIMESTAMP())")->execute();
    $made['chk'][] = $chk = (int)$conn->lastInsertId();
    $ins = $conn->prepare("INSERT INTO checklist_template_items (template_id, title, is_mandatory, sort_order) VALUES (?, ?, ?, ?)");
    $ins->execute([$chk, 'ZZ Take a snapshot', 1, 1]);
    $ins->execute([$chk, 'ZZ Install the updates', 1, 2]);
    $ins->execute([$chk, 'ZZ Tell the users', 0, 3]);

    echo "\nAttach\n";
    $made['changes'][] = $cid = ChangesService::createChange($conn, $ctx1, 1, ['title' => 'ZZ-CHK patch the file server', 'status' => 'Draft']);
    ok('a new change has no checklist', ChecklistsService::changeChecklists($conn, $cid) === []);
    ChecklistsService::attachTemplateToChange($conn, $ctx1, $cid, $chk);
    $lists = ChecklistsService::changeChecklists($conn, $cid);
    ok('attaching copies the template as one checklist', count($lists) === 1 && $lists[0]['title'] === 'ZZ Server patch');
    ok('with its three steps, in order', array_column($lists[0]['items'], 'title') === ['ZZ Take a snapshot', 'ZZ Install the updates', 'ZZ Tell the users']);
    ChecklistsService::attachTemplateToChange($conn, $ctx1, $cid, $chk, true);
    ok('"skip if attached" does not add it twice', count(ChecklistsService::changeChecklists($conn, $cid)) === 1);
    $conn->prepare("UPDATE checklist_template_items SET title = 'ZZ Take a backup' WHERE template_id = ? AND sort_order = 1")->execute([$chk]);
    ok('editing the template later leaves the change\'s copy alone',
        ChecklistsService::changeChecklists($conn, $cid)[0]['items'][0]['title'] === 'ZZ Take a snapshot');
    ok('the attach is in the change\'s history', (int)$conn->query("SELECT COUNT(*) FROM change_audit WHERE change_id = {$cid} AND action_type = 'checklist'")->fetchColumn() === 1);

    echo "\nAnswers\n";
    [$s1, $s2, $s3] = array_map(fn($i) => (int)$i['id'], $lists[0]['items']);
    ok('a failed step without a comment is refused', $code(fn() => ChecklistsService::setChangeItemResult($conn, $ctx1, $s2, 'fail', '  ')) === 'missing_field');
    ok('an unknown answer is refused', $code(fn() => ChecklistsService::setChangeItemResult($conn, $ctx1, $s2, 'maybe', null)) === 'invalid_field');
    ok('POSITIVE CONTROL: Done with no comment is fine', $code(fn() => ChecklistsService::setChangeItemResult($conn, $ctx1, $s1, 'pass', null)) === 'none');
    ok('a failed step with a comment is saved', $code(fn() => ChecklistsService::setChangeItemResult($conn, $ctx1, $s2, 'fail', 'ZZ KB123 would not install')) === 'none');
    $l = ChecklistsService::changeChecklists($conn, $cid)[0];
    ok('the counts: 2 of 3 answered, 1 failed', (int)$l['answered_items'] === 2 && (int)$l['failed_items'] === 1);
    ok('the step says who answered', $l['items'][0]['answered_by_name'] === 'ZZ test 1' && (int)$l['items'][0]['answered_by_id'] === $a1);
    ok('the failed step keeps its comment', $l['items'][1]['exception_note'] === 'ZZ KB123 would not install');
    $last = $conn->query("SELECT new_value FROM change_audit WHERE change_id = {$cid} AND action_type = 'checklist' ORDER BY id DESC LIMIT 1")->fetchColumn();
    ok('the answer is in the history with its comment', $last === '"ZZ Install the updates": Failed - ZZ KB123 would not install', (string)$last);
    ChecklistsService::setChangeItemResult($conn, $ctx1, $s1, '', null);
    ok('Clear takes the answer away', ChecklistsService::changeChecklists($conn, $cid)[0]['items'][0]['result'] === null);
    ChecklistsService::setChangeItemResult($conn, $ctx1, $s1, 'pass', null);

    echo "\nCompleting the change (Settings -> Approvals)\n";
    $setRequired('0');
    $made['changes'][] = $cid2 = ChangesService::createChange($conn, $ctx1, 1, ['title' => 'ZZ-CHK setting off', 'status' => 'Draft']);
    ChecklistsService::attachTemplateToChange($conn, $ctx1, $cid2, $chk);
    ok('setting off (the default): a change completes with steps unanswered',
        $code(fn() => ChangesService::updateChange($conn, $ctx1, $cid2, ['status' => 'Completed'])) === 'none');
    $setRequired('1');
    ChecklistsService::setChangeItemResult($conn, $ctx1, $s2, '', null);   // step 2 unanswered again
    ok('setting on: an unanswered mandatory step stops completion',
        $code(fn() => ChangesService::updateChange($conn, $ctx1, $cid, ['status' => 'Completed'])) === 'checklist_unanswered');
    ok('and the change is not completed', $conn->query("SELECT cs.stage FROM changes c JOIN change_statuses cs ON cs.id = c.status_id WHERE c.id = {$cid}")->fetchColumn() !== 'done');
    ChecklistsService::setChangeItemResult($conn, $ctx1, $s2, 'fail', 'ZZ KB123 would not install');
    ok('POSITIVE CONTROL: every mandatory step answered (a FAILED one counts, the optional one is left) - it completes',
        $code(fn() => ChangesService::updateChange($conn, $ctx1, $cid, ['status' => 'Completed'])) === 'none');
    ok('a change already completed can still be edited', $code(fn() => ChangesService::updateChange($conn, $ctx1, $cid2, ['title' => 'ZZ-CHK setting off, renamed'])) === 'none');

    echo "\nRemove\n";
    $listId = (int)ChecklistsService::changeChecklists($conn, $cid2)[0]['id'];
    ChecklistsService::removeChangeChecklist($conn, $ctx1, $listId);
    ok('removing a checklist takes it and its steps', ChecklistsService::changeChecklists($conn, $cid2) === []
        && (int)$conn->query("SELECT COUNT(*) FROM change_checklist_steps WHERE change_checklist_id = {$listId}")->fetchColumn() === 0);

    echo "\nA standard change template's checklist\n";
    $conn->prepare("INSERT INTO change_templates (name, open_fields, checklist_template_id, created_by_id, created_datetime)
                    VALUES ('ZZ Patch a server', 'description', ?, ?, UTC_TIMESTAMP())")->execute([$chk, $a1]);
    $made['tpl'][] = $tpl = (int)$conn->lastInsertId();
    ok('the version freezes the checklist', (ChangeTemplates::draftContent($conn, $tpl)['checklist_template_id'] ?? null) === $chk);
    $v = ChangeTemplates::submitVersion($conn, $tpl, $a2);
    ChangeTemplates::approveVersion($conn, $v, $a1, 'ZZ');
    $made['changes'][] = $cid3 = ChangesService::createChange($conn, new ActorContext($a2, null, 'ui', 'en', 'ZZ test 2'), 1,
        ['title' => 'ZZ-CHK from the template', 'status' => 'Draft', 'template_version_id' => $v, 'description' => '<p>FS01</p>']);
    $l3 = ChecklistsService::changeChecklists($conn, $cid3);
    ok('a change raised from it starts with the checklist', count($l3) === 1 && (int)$l3[0]['template_id'] === $chk && count($l3[0]['items']) === 3);
    $conn->prepare("INSERT INTO change_templates (name, open_fields, created_by_id, created_datetime) VALUES ('ZZ No checklist', 'description', ?, UTC_TIMESTAMP())")->execute([$a1]);
    $made['tpl'][] = $tpl2 = (int)$conn->lastInsertId();
    ok('POSITIVE CONTROL: a template without one freezes no checklist key', !array_key_exists('checklist_template_id', ChangeTemplates::draftContent($conn, $tpl2)));
} catch (Throwable $e) {
    ok('no unexpected error', false, get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($saved !== null) {
        $conn->prepare("DELETE FROM system_settings WHERE setting_key = 'change_checklist_require_answers'")->execute();
        if ($saved['v'] !== false) $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('change_checklist_require_answers', ?)")->execute([$saved['v']]);
    }
    foreach ($made['changes'] as $cid) {
        $own = $conn->prepare("SELECT 1 FROM changes WHERE id = ? AND title LIKE 'ZZ-%'");
        $own->execute([$cid]);
        if (!$own->fetchColumn()) continue;
        $conn->prepare("DELETE s FROM change_checklist_steps s JOIN change_checklists c ON c.id = s.change_checklist_id WHERE c.change_id = ?")->execute([$cid]);
        $conn->prepare("DELETE FROM change_checklists WHERE change_id = ?")->execute([$cid]);
        $conn->prepare("UPDATE changes SET approval_id = NULL WHERE id = ?")->execute([$cid]);
        $conn->prepare("DELETE FROM change_approvals WHERE change_id = ?")->execute([$cid]);
        $conn->prepare("DELETE FROM changes WHERE id = ? AND title LIKE 'ZZ-%'")->execute([$cid]);
    }
    foreach ($made['tpl'] as $t) {
        $conn->prepare("DELETE FROM change_template_teams WHERE template_id = ?")->execute([$t]);
        $conn->prepare("DELETE FROM change_template_versions WHERE template_id = ?")->execute([$t]);
        $conn->prepare("DELETE FROM change_templates WHERE id = ? AND name LIKE 'ZZ %'")->execute([$t]);
    }
    foreach ($made['chk'] as $t) {
        $conn->prepare("DELETE FROM checklist_template_items WHERE template_id = ?")->execute([$t]);
        $conn->prepare("DELETE FROM checklist_template_versions WHERE template_id = ?")->execute([$t]);
        $conn->prepare("DELETE FROM checklist_templates WHERE id = ? AND title LIKE 'ZZ %'")->execute([$t]);
    }
    $left = (int)$conn->query("SELECT COUNT(*) FROM changes WHERE title LIKE 'ZZ-CHK%'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM checklist_templates WHERE title LIKE 'ZZ %'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM change_checklist_steps WHERE title LIKE 'ZZ %'")->fetchColumn();
    echo "\nTidy: " . ($left === 0 ? 'nothing left behind' : "LEFT BEHIND: {$left} row(s)") . "\n";
}

printf("\n%d passed, %d failed\n", $pass, $fail);
exit($fail ? 1 : 0);
