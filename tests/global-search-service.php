<?php
/* 🔴 NEVER OVER THE WEB. A test writes to the real tables. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GlobalSearchService: keywords, scope builders (analyst and API key), the
 * install switch and the result shape.
 *
 *   php tests/global-search-service.php
 */
require_once __DIR__ . '/support/global-search-fixtures.php';
require_once __DIR__ . '/../includes/search/global.php';
require_once __DIR__ . '/../includes/services/search.php';
require_once __DIR__ . '/../api/v1/lib/auth.php';   // apiEffectiveCompanyScope() for the key fixtures

$conn = connectToDatabase();
$pass = 0; $fail = 0;
function check(string $label, $got, $want): void {
    global $pass, $fail;
    if ($got === $want) { $pass++; echo "  ok   $label\n"; return; }
    $fail++;
    echo "  FAIL $label\n         got:  " . var_export($got, true) . "\n         want: " . var_export($want, true) . "\n";
}
/** [type:id, ...] of every record in a service result, sorted. */
function ids(array $res): array {
    $out = [];
    foreach (($res['groups'] ?? []) as $g) foreach ($g['results'] as $r) $out[] = $r['type'] . ':' . $r['id'];
    foreach (($res['results'] ?? []) as $r) $out[] = $r['type'] . ':' . $r['id'];
    sort($out);
    return $out;
}

$W = 'zzgspebble';
$f = [];
$extraTasks = [];
$setting = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'global_search_enabled'")->fetchColumn();
try {
    $f = gsFixtures($conn, $W);
    $full = $f['analyst']['full']; $onlyA = $f['analyst']['onlyA'];
    $svc = fn(array $scope, string $q, array $o = []) => GlobalSearchService::search($conn, $scope, $q, $o);

    echo "Setting\n";
    $conn->exec("DELETE FROM system_settings WHERE setting_key = 'global_search_enabled'");
    check('setting_defaults_off', globalSearchEnabled($conn), false);
    $conn->exec("INSERT INTO system_settings (setting_key, setting_value) VALUES ('global_search_enabled', '1')");
    check('...on when set to 1', globalSearchEnabled($conn), true);

    echo "Fail closed\n";
    // A scope with no analyst (hand-built, or a builder bug) must not see members-only projects.
    $noAnalyst = searchScopeForAnalystAllCompanies($conn, $onlyA);
    unset($noAnalyst['analyst_id'], $noAnalyst['record_clause']);   // the service builds the clause itself
    $got = ids($svc($noAnalyst, "in:projects $W", ['limit' => 100]));
    check('scope_without_analyst_hides_members_only_projects', in_array('project:' . $f['project']['private'], $got, true), false);
    check('POSITIVE CONTROL: ...and still finds an ordinary project', in_array('project:' . $f['project']['A'], $got, true), true);

    echo "Explained non-answers\n";
    $sFull = searchScopeForAnalystAllCompanies($conn, $full);
    $r = $svc($sFull, 'in:tasks after:2026-01-01');
    check('keyword_only_query_explains', [$r['ok'], $r['reason']], [false, 'no_usable_terms']);
    if (searchMinTokenSize($conn) >= 3) {
        $r = $svc($sFull, 'to do');
        check('short_words_dropped_and_reported', [$r['reason'], $r['dropped']], ['no_usable_terms', ['to', 'do']]);
    } else {
        echo "  skip short_words_dropped_and_reported (innodb_ft_min_token_size < 3)\n";
    }

    echo "Companies\n";
    $sA = searchScopeForAnalystAllCompanies($conn, $onlyA);
    $hidden = $svc($sA, "company:\"{$f['tenant_name']['B']}\" $W");
    $nowhere = $svc($sA, "company:ZZgsNoSuchCo $W");
    check('company_inaccessible_equals_nonexistent', $hidden, $nowhere);
    check('...no groups, a notice', [$hidden['groups'], in_array('company_not_found', $hidden['notices'], true)], [[], true]);
    $r = $svc($sFull, "company:\"{$f['tenant_name']['A']}\" $W");
    $got = ids($r);
    check('company_narrows: A task in', in_array('task:' . $f['task']['A'], $got, true), true);
    check('...B task out', in_array('task:' . $f['task']['B'], $got, true), false);
    check('...shared article still in', in_array('kb_article:' . $f['article']['shared'], $got, true), true);
    // A staff-only article is is_internal in the corpus, but it is not an internal note.
    $kb = array_values(array_filter($svc($sFull, "in:knowledge $W")['results'] ?? [], fn($x) => $x['id'] === $f['article']['shared']))[0] ?? null;
    check('an_internal_audience_article_is_not_an_internal_note', $kb['internal'] ?? 'missing', false);
    check('...Default (NULL) task out', in_array('task:' . $f['task']['null'], $got, true), false);
    // Documents are found in every company through their parent, and company: narrows them too.
    $docs = ids($svc($sFull, "in:documents $W", ['limit' => 100]));
    check('documents_in_every_company: A and B documents', [in_array('document:' . $f['document']['live'], $docs, true), in_array('document:' . $f['document']['B'], $docs, true)], [true, true]);
    $docs = ids($svc($sFull, "company:\"{$f['tenant_name']['A']}\" in:documents $W", ['limit' => 100]));
    check('company_narrows_documents: A document in, B document out', [in_array('document:' . $f['document']['live'], $docs, true), in_array('document:' . $f['document']['B'], $docs, true)], [true, false]);
    // ...by the PARENT's company, not the document row's: a row that says A on a
    // document whose only parent is in B stays out of company:A.
    $conn->prepare("UPDATE search_documents SET tenant_id = ? WHERE source_type = 'document' AND source_id = ?")->execute([$f['tenant']['A'], $f['document']['B']]);
    try {
        $docs = ids($svc($sFull, "company:\"{$f['tenant_name']['A']}\" in:documents $W", ['limit' => 100]));
        check('company_narrows_documents_by_parent', in_array('document:' . $f['document']['B'], $docs, true), false);
        $docs = ids($svc($sFull, "in:documents $W", ['limit' => 100]));
        check('POSITIVE CONTROL: ...found without company:', in_array('document:' . $f['document']['B'], $docs, true), true);
    } finally {
        $conn->prepare("UPDATE search_documents SET tenant_id = ? WHERE source_type = 'document' AND source_id = ?")->execute([$f['tenant']['B'], $f['document']['B']]);
    }
    // Two companies with the same name: company: means both of them, not whichever has the lower id.
    $conn->prepare("UPDATE tenants SET name = ? WHERE id = ?")->execute([$f['tenant_name']['A'], $f['tenant']['B']]);
    try {
        $got = ids($svc($sFull, "company:\"{$f['tenant_name']['A']}\" in:tasks $W", ['limit' => 100]));
        check('company_name_shared_by_two_searches_both: A task', in_array('task:' . $f['task']['A'], $got, true), true);
        check('...B task', in_array('task:' . $f['task']['B'], $got, true), true);
        $got = ids($svc($sA, "company:\"{$f['tenant_name']['A']}\" in:tasks $W", ['limit' => 100]));
        check('...but only the ones this reader may see', in_array('task:' . $f['task']['B'], $got, true), false);
    } finally {
        $conn->prepare("UPDATE tenants SET name = ? WHERE id = ?")->execute([$f['tenant_name']['B'], $f['tenant']['B']]);
    }

    echo "Groups and paging\n";
    $r = $svc($sFull, "in:tasks $W", ['limit' => 1]);
    check('single_group_is_flat_and_paged: total', [$r['group'] ?? null, $r['total'] ?? null, count($r['results'] ?? [])], ['tasks', 3, 1]);
    $r2 = $svc($sFull, "in:tasks $W", ['limit' => 1, 'offset' => 1]);
    check('...offset gives another record', ($r2['results'][0]['id'] ?? 0) !== ($r['results'][0]['id'] ?? 0), true);
    // "More" pages by what the index ranked, not by the rows drawn: a record
    // dropped while drawing (gone since the query) must not shift the next page.
    check('next_offset_counts_ranked_records', [$r['next_offset'] ?? 'missing', $r2['next_offset'] ?? 'missing'], [1, 2]);
    $r3 = $svc($sFull, "in:tasks $W", ['limit' => 1, 'offset' => 2]);
    check('...null on the last page', array_key_exists('next_offset', $r3) ? $r3['next_offset'] : 'missing', null);
    for ($i = 0; $i < 3; $i++) {
        $conn->prepare("INSERT INTO tasks (title, description, created_by_id, tenant_id) VALUES (?,?,?,?)")
             ->execute(["ZZgs extra $i", "$W extra", $full, $f['tenant']['A']]);
        $extraTasks[] = $tid = (int)$conn->lastInsertId();
        searchIndexRecord($conn, 'task', $tid);
    }
    $r = $svc($sFull, $W);
    $tasks = array_values(array_filter($r['groups'], fn($g) => $g['group'] === 'tasks'))[0] ?? null;
    check('top_three_per_group', [$tasks['total'] ?? null, count($tasks['results'] ?? [])], [6, 3]);
    $one = $tasks['results'][0] ?? [];
    check('a record has its display fields', array_keys($one), ['type', 'id', 'title', 'reference', 'company_id', 'company_name', 'created', 'link', 'doc_kind', 'snippet', 'matched', 'internal', 'status', 'department']);
    check('...link from entityLink()', $one['link'] ?? null, 'tasks/?task=' . ($one['id'] ?? 0));
    check('...the title comes from the record, not the index', str_starts_with((string)($one['title'] ?? ''), 'ZZgs'), true);
    $two = array_column($svc($sFull, "in:tasks in:changes $W")['groups'], 'group'); sort($two);
    check('two in: groups give grouped results', $two, ['changes', 'tasks']);
    // counts: every group the reader may search, whatever in: chose (the page's tabs and type ticks).
    $c = $svc($sFull, "in:changes $W");
    check('counts_cover_every_group: tasks counted under in:changes', (int)((array)($c['counts'] ?? []))['tasks'] ?? -1, 6);
    // sort=newest: the record's created date, newest first, not relevance.
    $conn->prepare("UPDATE tasks SET created_datetime = '2031-01-01 09:00:00' WHERE id = ?")->execute([$extraTasks[0]]);
    searchIndexRecord($conn, 'task', $extraTasks[0]);
    $n = $svc($sFull, "in:tasks $W", ['limit' => 100, 'sort' => 'newest']);
    check('sort_newest_puts_newest_created_first', [$n['sort'] ?? null, $n['results'][0]['id'] ?? 0], ['newest', $extraTasks[0]]);
    $dates = array_column($n['results'] ?? [], 'created');
    $sorted = $dates; rsort($sorted);
    check('...and the rest in created order', $dates, $sorted);
    check('...anything else is relevance', $svc($sFull, "in:tasks $W", ['sort' => 'DROP TABLE'])['sort'] ?? null, 'relevance');
    check('a group the reader may not open is dropped', $svc(searchScopeForAnalystAllCompanies($conn, $full, ['allowed_modules' => ['tasks']]), "in:changes $W")['groups'], []);
    // Full-text work per grouped search: one counts query, then rank + hits per
    // group shown - no per-group COUNT the counts query already answered.
    $counting = new class ('mysql:host=' . DB_SERVER . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USERNAME, DB_PASSWORD, dbConnectionOptions()) extends PDO {
        public int $fulltext = 0;
        public function prepare(string $query, array $options = []): PDOStatement|false {
            if (str_contains($query, 'AGAINST')) $this->fulltext++;
            return parent::prepare($query, $options);
        }
    };
    $counting->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $res = GlobalSearchService::search($counting, searchScopeForAnalystAllCompanies($counting, $full), $W);
    $shown = count($res['groups']);
    check('grouped_search_full_text_queries: 1 + 2 per group', [$shown > 1, $counting->fulltext], [true, 1 + 2 * $shown]);
    check('unknown module notice reaches the result', in_array('unknown_module:widgets', $svc($sFull, "in:widgets $W")['notices'], true), true);
    // A stopword is dropped the same way by the counts and by the list, so a
    // group's total always matches its own list.
    $stop = array_values(array_intersect(['the', 'how', 'with', 'about'], searchStopwords($conn)))[0] ?? null;
    if ($stop === null) {
        echo "  skip counts_and_list_drop_the_same_stopwords (stopwords off on this server)\n";
    } else {
        $grouped = array_column($svc($sFull, "$stop $W")['groups'], 'total', 'group');
        $single  = $svc($sFull, "in:tasks $stop $W", ['limit' => 100]);
        check("counts_and_list_drop_the_same_stopwords: '$stop'", [$grouped['tasks'] ?? 0, $single['total'] ?? null], [6, 6]);
    }

    echo "company: never widens the caller's scope\n";
    // A one-company scope (the active company A): company: may pick A, nothing else.
    $oneCo = searchScopeForAnalyst($conn, $full, ['tenant_id' => $f['tenant']['A'], 'include_default' => false, 'require_ticket' => false, 'include_internal' => true]);
    $defaultName = (string)(getTenantById($conn, getDefaultTenantId($conn))['name'] ?? '');
    $r = $svc($oneCo, "company:\"$defaultName\" $W");
    check('company_keyword_cannot_widen_a_one_company_scope', [$r['groups'], in_array('company_not_found', $r['notices'], true)], [[], true]);
    $got = ids($svc($oneCo, "company:\"{$f['tenant_name']['A']}\" in:tasks $W", ['limit' => 100]));
    check('POSITIVE CONTROL: ...the scope\'s own company works', in_array('task:' . $f['task']['A'], $got, true), true);

    echo "API key scope\n";
    $key = fn(array $perms, ?array $companies) => ['id' => 0, 'analyst_id' => $full, 'permissions' => $perms,
        'company_scope' => apiEffectiveCompanyScope($conn, $full, $companies)];
    $allRead = ['tickets' => ['read'], 'ticket_notes' => ['read'], 'tasks' => ['read'], 'changes' => ['read'], 'problems' => ['read'],
                'contracts' => ['read'], 'projects' => ['read'], 'knowledge' => ['read'], 'documents' => ['read']];
    $groupsOf = fn(array $res) => array_column($res['groups'], 'group');
    $r = $svc(searchScopeForApiKey($conn, $key($allRead, null)), $W);
    check('POSITIVE CONTROL: a key with changes:read gets changes', in_array('changes', $groupsOf($r), true), true);
    $noCh = $allRead; unset($noCh['changes']);
    check('api_scope_respects_key: no changes:read, no changes', in_array('changes', $groupsOf($svc(searchScopeForApiKey($conn, $key($noCh, null)), $W)), true), false);
    $r = $svc(searchScopeForApiKey($conn, $key($allRead, [$f['tenant']['A']])), "in:tasks $W", ['limit' => 100]);
    $got = ids($r);
    check('key limited to company A: A task in', in_array('task:' . $f['task']['A'], $got, true), true);
    check('...B task out', in_array('task:' . $f['task']['B'], $got, true), false);
    $noNotes = $allRead; unset($noNotes['ticket_notes']);
    check('no ticket_notes:read -> internal notes excluded', searchScopeForApiKey($conn, $key($noNotes, null))['exclude_internal_notes'], true);
    check('ticket_notes:read -> internal notes included', searchScopeForApiKey($conn, $key($allRead, null))['exclude_internal_notes'], false);
    check('documents_through_every_module_the_analyst_has', array_key_exists('document_modules', searchScopeForApiKey($conn, $key($allRead, null)))
        && searchScopeForApiKey($conn, $key($allRead, null))['document_modules'] === modulesWithoutSwitchedOff($conn, getAnalystAllowedModules($conn, $full)), true);

    echo "MCP: what a key may search follows its ticket text level\n";
    // Two tickets: one whose only match is a customer message, one whose only
    // match is a staff note. A key at 'none' must not learn either exists by searching.
    $mcpKey = ['id' => 0, 'analyst_id' => $full, 'permissions' => ['mcp' => ['read']], 'company_scope' => apiEffectiveCompanyScope($conn, $full, null)];
    $tk = [];
    foreach (['msg' => SEARCH_SOURCE_EMAIL, 'note' => SEARCH_SOURCE_NOTE] as $k => $src) {
        $conn->prepare("INSERT INTO tickets (ticket_number, subject, tenant_id, created_datetime) VALUES (?, ?, NULL, UTC_TIMESTAMP())")
             ->execute(['ZZGS-' . bin2hex(random_bytes(3)), "ZZgs mcp $k ticket"]);
        $tk[$k] = (int)$conn->lastInsertId();
        searchCorpusUpsert($conn, ['source_type' => $src, 'source_id' => 2140000000 + $tk[$k], 'ticket_id' => $tk[$k],
            'tenant_scope' => SEARCH_SCOPE_DEFAULT, 'title' => 'x', 'body' => 'zzgsmcplevel secret words']);
    }
    try {
        $found = fn(string $level) => array_values(array_intersect(ids($svc(searchScopeForApiKey($conn, $mcpKey, false, $level), 'in:tickets zzgsmcplevel', ['limit' => 100])),
                                                                  ['ticket:' . $tk['msg'], 'ticket:' . $tk['note']]));
        check('level_none_finds_neither', $found('none'), []);
        check('level_notes_finds_the_note_only', $found('notes'), ['ticket:' . $tk['note']]);
        $both = ['ticket:' . $tk['msg'], 'ticket:' . $tk['note']]; sort($both);
        check('POSITIVE CONTROL: level messages finds both', $found('messages'), $both);
        check('REST (no level) is unchanged', count(array_intersect(ids($svc(searchScopeForApiKey($conn, $key($allRead, null)), 'in:tickets zzgsmcplevel', ['limit' => 100])), $both)), 2);
    } finally {
        foreach ($tk as $id) {
            $conn->prepare("DELETE FROM search_documents WHERE ticket_id = ?")->execute([$id]);
            $conn->prepare("DELETE FROM tickets WHERE id = ?")->execute([$id]);
        }
    }

    echo "MCP / Talk: confidential tickets stay out (Tickets -> Settings 'block', the AI rule)\n";
    // Two tickets matching one word: an ordinary one, and one marked confidential. Under the
    // default 'block' policy an AI search must not find the confidential one - not even its
    // reference, which would tell the AI the words are in it. The page and REST still do.
    require_once __DIR__ . '/../includes/ticket_sensitivity.php';
    if (!ticketSensitivityReady($conn)) {
        echo "  skip confidential checks (tickets.sensitivity not created yet)\n";
    } else {
        $policyWas = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'ticket_ai_confidential'")->fetchColumn();
        $setPolicy = function ($v) use ($conn) {
            if ($v === false || $v === null) $conn->exec("DELETE FROM system_settings WHERE setting_key = 'ticket_ai_confidential'");
            else $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('ticket_ai_confidential', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$v]);
        };
        $ct = [];
        foreach (['plain' => 'normal', 'secret' => 'confidential'] as $k => $sens) {
            $conn->prepare("INSERT INTO tickets (ticket_number, subject, tenant_id, sensitivity, created_datetime) VALUES (?, ?, NULL, ?, UTC_TIMESTAMP())")
                 ->execute(['ZZGS-' . bin2hex(random_bytes(3)), "ZZgs confidential $k zzgsconfword", $sens]);
            $ct[$k] = (int)$conn->lastInsertId();
            searchCorpusUpsert($conn, ['source_type' => SEARCH_SOURCE_TICKET, 'source_id' => $ct[$k], 'ticket_id' => $ct[$k],
                'tenant_scope' => SEARCH_SCOPE_DEFAULT, 'title' => "ZZgs confidential $k zzgsconfword", 'body' => 'zzgsconfword in the body too']);
            searchCorpusUpsert($conn, ['source_type' => SEARCH_SOURCE_NOTE, 'source_id' => 2150000000 + $ct[$k], 'ticket_id' => $ct[$k],
                'tenant_scope' => SEARCH_SCOPE_DEFAULT, 'title' => 'x', 'body' => 'a note saying zzgsconfword']);
        }
        try {
            $mine = ['ticket:' . $ct['plain'], 'ticket:' . $ct['secret']];
            $hits = fn(array $scope) => array_values(array_intersect(ids($svc($scope, 'in:tickets zzgsconfword', ['limit' => 100])), $mine));
            $setPolicy(false);   // never saved = block
            check('MCP (block): the confidential ticket is not found, not even by its note', $hits(searchScopeForApiKey($conn, $mcpKey, false, 'messages')), ['ticket:' . $ct['plain']]);
            check('POSITIVE CONTROL: MCP finds the ordinary one', in_array('ticket:' . $ct['plain'], $hits(searchScopeForApiKey($conn, $mcpKey, false, 'messages')), true), true);
            $both = $mine; sort($both);
            check('the page (an analyst, not an AI) still finds both', $hits(searchScopeForAnalystAllCompanies($conn, $full)), $both);
            check('REST (an API key, not an AI) still finds both', $hits(searchScopeForApiKey($conn, $key($allRead, null))), $both);
            $setPolicy('allow');
            check("Tickets -> Settings 'allow': MCP finds both", $hits(searchScopeForApiKey($conn, $mcpKey, false, 'messages')), $both);
        } finally {
            $setPolicy($policyWas);
            foreach ($ct as $id) {
                $conn->prepare("DELETE FROM search_documents WHERE ticket_id = ?")->execute([$id]);
                $conn->prepare("DELETE FROM tickets WHERE id = ?")->execute([$id]);
            }
        }
    }

    echo "global_search starts off for Talk (Ed, 7 December 2026)\n";
    require_once __DIR__ . '/../includes/mcp/tools.php';
    $gsTool = mcpTools()['global_search'] ?? null;
    check('global_search is sensitive', !empty($gsTool['sensitive']), true);
    require_once __DIR__ . '/../includes/ai_tool_doors.php';
    $doorsWas = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'ai_door_tools'")->fetchColumn();
    $conn->exec("DELETE FROM system_settings WHERE setting_key = 'ai_door_tools'");
    aiDoorToolChoices($conn, true);
    try {
        check('...so Talk starts without it', aiDoorToolAllowed($conn, 'talk', 'global_search', $gsTool ?? []), false);
    } finally {
        if ($doorsWas !== false) $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('ai_door_tools', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$doorsWas]);
        aiDoorToolChoices($conn, true);
    }

    echo "Results rows\n";
    if (isMultiTenant($conn)) {
        $dname = (string)$conn->query("SELECT name FROM tenants WHERE id = " . (int)getDefaultTenantId($conn))->fetchColumn();
        $row = null;
        foreach (($svc(searchScopeForAnalystAllCompanies($conn, $full), "in:tasks $W", ['limit' => 100])['results'] ?? []) as $r) {
            if ($r['type'] === 'task' && $r['id'] === $f['task']['null']) $row = $r;
        }
        check('a_record_with_no_company_is_named_as_the_default_company', $row['company_name'] ?? null, $dname);
    } else {
        echo "  skip a_record_with_no_company_is_named_as_the_default_company (single-company install)\n";
    }
    $conn->prepare("UPDATE documents SET kind = 'link', external_url = 'https://example.invalid/zz' WHERE id = ?")->execute([$f['document']['live']]);
    $kinds = [];
    foreach (($svc(searchScopeForAnalystAllCompanies($conn, $full), "in:documents $W", ['limit' => 100])['results'] ?? []) as $r) $kinds[$r['id']] = $r['doc_kind'];
    check('a_link_document_says_so', $kinds[$f['document']['live']] ?? null, 'link');
    $conn->prepare("UPDATE documents SET kind = 'file', external_url = NULL WHERE id = ?")->execute([$f['document']['live']]);
    $r = $svc(searchScopeForAnalystAllCompanies($conn, $full), $W . str_repeat(' ', GlobalSearchService::MAX_QUERY_LENGTH) . ' in:changes');
    check('every_door_cuts_the_query_at_the_same_length (an in: past the cut is ignored)', [isset($r['groups']) && $r['groups'] !== [], isset($r['group'])], [true, false]);
} finally {
    foreach ($extraTasks as $id) {
        $conn->prepare("DELETE FROM search_documents WHERE source_type = 'task' AND source_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM tasks WHERE id = ?")->execute([$id]);
    }
    if ($f) gsFixturesDrop($conn, $f);
    $conn->exec("DELETE FROM system_settings WHERE setting_key = 'global_search_enabled'");
    if ($setting !== false) {
        $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('global_search_enabled', ?)")->execute([$setting]);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
