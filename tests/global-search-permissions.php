<?php
/* 🔴 NEVER OVER THE WEB. A test writes to the real tables. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Global Search must never return a record from a module or company the
 * analyst cannot open, and must judge it INSIDE the query.
 *
 * Every denial has a positive control: the same record, found once the
 * permission is there. A check that only proves absence passes just as happily
 * when the index is empty or the query is broken.
 *
 *   php tests/global-search-permissions.php
 */
require_once __DIR__ . '/support/global-search-fixtures.php';

$conn = connectToDatabase();
$pass = 0; $fail = 0;
function check(string $label, $got, $want): void {
    global $pass, $fail;
    if ($got === $want) { $pass++; echo "  ok   $label\n"; return; }
    $fail++;
    echo "  FAIL $label\n         got:  " . var_export($got, true) . "\n         want: " . var_export($want, true) . "\n";
}

// TRAP: isMultiTenant() is cached for the whole run, so it is asked only AFTER the
// fixtures have added their two companies (below). Asked first, as it was, a
// single-company install stayed "single company" for the whole run and the
// cross-company checks failed falsely.

$W = 'zzgsquartz';
$f = [];
try {
    $f = gsFixtures($conn, $W);
    if (!isMultiTenant($conn)) { echo "SKIP: the fixtures could not make this a multi-company install\n"; }
    $full   = $f['analyst']['full'];
    $onlyA  = $f['analyst']['onlyA'];
    $member = $f['analyst']['member'];
    $finds  = fn(array $scope, string $type, int $id) => gsFinds($conn, $scope, $W, $type, $id);

    echo "Modules\n";
    $allMods = gsAllCompaniesScope($conn, $full);
    check('POSITIVE CONTROL: full finds the change', $finds($allMods, 'change', $f['change']['A']), true);
    $noChanges = gsAllCompaniesScope($conn, $full, ['allowed_modules' => ['tickets', 'tasks', 'problems', 'contracts', 'projects', 'knowledge']]);
    check('no_module_no_hits: without Changes, no change', $finds($noChanges, 'change', $f['change']['A']), false);
    check('...still finds a task', $finds($noChanges, 'task', $f['task']['A']), true);
    $res = searchCorpusQuery($conn, $W, $noChanges, ['limit' => 100]);
    $types = [];
    foreach ($res['results'] as $g) foreach ($g['hits'] as $h) $types[$h['source_type']] = true;
    check('...and the count holds no change either', isset($types['change']), false);

    echo "Companies\n";
    $scopeA = gsAllCompaniesScope($conn, $onlyA);
    check('POSITIVE CONTROL: onlyA finds the A task', $finds($scopeA, 'task', $f['task']['A']), true);
    foreach (['task', 'change', 'problem', 'contract', 'project'] as $type) {
        check("other_company_hidden: B $type", $finds($scopeA, $type, $f[$type]['B']), false);
        check("...full finds B $type", $finds($allMods, $type, $f[$type]['B']), true);
    }
    check('null_company_task_needs_default: onlyA', $finds($scopeA, 'task', $f['task']['null']), false);
    check('...full (has Default) finds it', $finds($allMods, 'task', $f['task']['null']), true);
    check('shared_article_visible_to_all: onlyA', $finds($scopeA, SEARCH_SOURCE_KB_ARTICLE, $f['article']['shared']), true);
    check('...but not the B article', $finds($scopeA, SEARCH_SOURCE_KB_ARTICLE, $f['article']['B']), false);

    echo "Record rules\n";
    check('members_only_project_hidden_from_non_member', $finds($scopeA, 'project', $f['project']['private']), false);
    check('POSITIVE CONTROL: the member finds it', $finds(gsAllCompaniesScope($conn, $member), 'project', $f['project']['private']), true);
    check('archived_article_excluded', $finds($allMods, SEARCH_SOURCE_KB_ARTICLE, $f['article']['archived']), false);
    check('draft_article_included', $finds($allMods, SEARCH_SOURCE_KB_ARTICLE, $f['article']['draft']), true);
    check('deleted_document_excluded', $finds($scopeA, SEARCH_SOURCE_DOCUMENT, $f['document']['deleted']), false);
    check('POSITIVE CONTROL: the live document is found (active company A)', $finds($scopeA, SEARCH_SOURCE_DOCUMENT, $f['document']['live']), true);

    echo "Documents across companies (parent decides)\n";
    check('document_found_through_parent_in_other_company: full finds the B document', $finds($allMods, SEARCH_SOURCE_DOCUMENT, $f['document']['B']), true);
    check('document_hidden_when_parent_company_out_of_reach: onlyA', $finds($scopeA, SEARCH_SOURCE_DOCUMENT, $f['document']['B']), false);
    // Naming company B in the scope must not let onlyA past the parent check:
    // the document clause keeps only the companies the analyst may reach.
    $widened = gsAllCompaniesScope($conn, $onlyA, ['tenant_ids' => [$f['tenant']['A'], $f['tenant']['B']]]);
    check('document_clause_cannot_be_widened_by_the_caller', $finds($widened, SEARCH_SOURCE_DOCUMENT, $f['document']['B']), false);
    check('POSITIVE CONTROL: ...the A document is still found that way', $finds($widened, SEARCH_SOURCE_DOCUMENT, $f['document']['live']), true);
    $conn->prepare("UPDATE tasks SET tenant_id = ? WHERE id = ?")->execute([$f['tenant']['A'], $f['task']['B']]);
    // The document is still company B's own (D12: its row keeps its company), so
    // onlyA does not get it through a parent that moved to A - not even by naming
    // B, which the scope builder now cuts back to A (PR #537 review). This check
    // used to expect true, which only held because naming B widened the scope.
    check('document_keeps_its_own_company: B task moved to A, onlyA still cannot get the B document', $finds(gsAllCompaniesScope($conn, $onlyA, ['tenant_ids' => [$f['tenant']['A'], $f['tenant']['B']]]), SEARCH_SOURCE_DOCUMENT, $f['document']['B']), false);
    check('POSITIVE CONTROL: full still finds the B document through its moved parent', $finds($allMods, SEARCH_SOURCE_DOCUMENT, $f['document']['B']), true);
    $conn->prepare("UPDATE tasks SET tenant_id = ? WHERE id = ?")->execute([$f['tenant']['B'], $f['task']['B']]);

    echo "Knowledge access lists (the article's own list, in every search)\n";
    $kb = SEARCH_SOURCE_KB_ARTICLE; $restricted = $f['article']['restricted'];
    check('access_list_article_hidden_from_analyst_not_on_list', $finds($allMods, $kb, $restricted), false);
    check('POSITIVE CONTROL: the analyst on the list finds it', $finds(gsAllCompaniesScope($conn, $member), $kb, $restricted), true);
    // Ctrl-K's content block builds its scope exactly like this (api/system/global_search.php).
    $palette = fn(int $who) => searchScopeForAnalyst($conn, $who, [
        'include_internal' => true,
        'source_types'     => array_merge(searchTicketSourceTypes(), [SEARCH_SOURCE_KB_ARTICLE]),
    ]);
    check('ctrl_k_follows_access_list: not on the list, not in the palette', $finds($palette($full), $kb, $restricted), false);
    check('POSITIVE CONTROL: on the list, in the palette', $finds($palette($member), $kb, $restricted), true);
    check('POSITIVE CONTROL: the palette still finds an unrestricted shared article', $finds($palette($full), $kb, $f['article']['shared']), true);

    echo "Live company (no re-index)\n";
    $conn->prepare("UPDATE changes SET tenant_id = ? WHERE id = ?")->execute([$f['tenant']['B'], $f['change']['A']]);
    check('moved_record_hidden_from_old_company_without_reindex', $finds($scopeA, 'change', $f['change']['A']), false);
    $conn->prepare("UPDATE changes SET tenant_id = ? WHERE id = ?")->execute([$f['tenant']['A'], $f['change']['A']]);
    check('POSITIVE CONTROL: moved back, found again', $finds($scopeA, 'change', $f['change']['A']), true);

    echo "Fail closed\n";
    check('empty_company_set_matches_nothing', $finds(gsAllCompaniesScope($conn, $full, ['tenant_ids' => []]), 'task', $f['task']['A']), false);
    check('empty company set: shared article too', $finds(gsAllCompaniesScope($conn, $full, ['tenant_ids' => []]), SEARCH_SOURCE_KB_ARTICLE, $f['article']['shared']), false);

    echo "Legacy scopes unchanged\n";
    // The inbox scope: tickets only, active company. Our records never appear in it.
    $inbox = searchScopeForAnalyst($conn, $full, ['include_internal' => true, 'require_ticket' => true]);
    check('legacy_scope_unchanged: inbox scope has no record rows', $finds($inbox, 'task', $f['task']['A']), false);
    // A raw scope with no allowed_modules key (tests/search/run.php style) filters no source types.
    $raw = ['tenant_id' => null, 'include_internal' => true, 'source_types' => ['task']];
    check('raw scope without allowed_modules still finds a task', $finds($raw, 'task', $f['task']['A']), true);
} finally {
    if ($f) gsFixturesDrop($conn, $f);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
