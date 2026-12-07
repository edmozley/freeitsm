<?php
/* 🔴 NEVER OVER THE WEB. A test writes to the real tables. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Global Search in the browser: the results endpoint and page, the home-page
 * box (its own tick, D7) and the Ctrl-K row - all absent until an administrator
 * switches Global Search on - and the preview badges on the results page (D8).
 *
 * Over real HTTP with a session written for the call (run as www-data so the
 * web server can read it). Needs FREEITSM_TEST_URL, e.g. http://localhost
 * inside the app container.
 *
 *   php tests/global-search-ui.php
 */
require_once __DIR__ . '/support/global-search-fixtures.php';
require_once __DIR__ . '/../includes/search/global.php';
require_once __DIR__ . '/../includes/search/keywords.php';

$conn = connectToDatabase();
$pass = 0; $fail = 0;
function check(string $label, $got, $want): void {
    global $pass, $fail;
    if ($got === $want) { $pass++; echo "  ok   $label\n"; return; }
    $fail++;
    echo "  FAIL $label\n         got:  " . var_export($got, true) . "\n         want: " . var_export($want, true) . "\n";
}

$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if ($base === '') { echo "SKIPPED: set FREEITSM_TEST_URL to this install's address.\n"; exit(0); }

$W = 'zzgsui';
$f = [];
$snaps = [];
foreach ([GLOBAL_SEARCH_SETTING, GLOBAL_SEARCH_HOME_BOX_SETTING] as $k) {
    $snaps[$k] = globalSearchSettingGet($conn, $k);
}
$sessions = [];
$adminId = 0;
$noModId = 0;
try {
    $f = gsFixtures($conn, $W);
    $analyst = $f['analyst']['full'];

    /** GET a page as this analyst - or POST JSON to it; returns [status, body, Location]. */
    $get = function (string $path, int $analystId, ?array $post = null) use ($base, &$sessions): array {
        $sid = 'zzgs' . bin2hex(random_bytes(8));
        $dir = rtrim((string)(ini_get('session.save_path') ?: sys_get_temp_dir()), '/\\');
        file_put_contents("$dir/sess_$sid", 'analyst_id|i:' . $analystId . ';analyst_name|s:4:"ZZgs";csrf_token|s:4:"zzgs";');
        $sessions[] = "$dir/sess_$sid";
        $ch = curl_init("$base/$path");
        $headers = ["Cookie: PHPSESSID=$sid"];
        if ($post !== null) {
            $headers = array_merge($headers, ['Content-Type: application/json', 'X-CSRF-Token: zzgs', 'Sec-Fetch-Site: same-origin']);
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($post)]);
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => true,
            CURLOPT_HTTPHEADER => $headers]);
        $raw = (string)curl_exec($ch);
        $hs  = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $head = substr($raw, 0, $hs);
        preg_match('~^Location:\s*(\S+)~mi', $head, $loc);
        return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), substr($raw, $hs), $loc[1] ?? null];
    };
    $off = fn() => $conn->exec("DELETE FROM system_settings WHERE setting_key = '" . GLOBAL_SEARCH_SETTING . "'");
    $on  = fn() => globalSearchSettingPut($conn, GLOBAL_SEARCH_SETTING, '1');
    $box = fn(bool $v) => globalSearchSettingPut($conn, GLOBAL_SEARCH_HOME_BOX_SETTING, $v ? '1' : '0');
    $conn->exec("DELETE FROM system_settings WHERE setting_key = '" . GLOBAL_SEARCH_HOME_BOX_SETTING . "'");

    echo "Switched off\n";
    $off();
    [$code, , $loc] = $get('search/?q=' . $W, $analyst);
    check('off_page_redirects', [$code, $loc !== null && !str_contains($loc, 'search')], [302, true]);
    [$code] = $get('api/search/query.php?q=' . $W, $analyst);
    check('off_endpoint_404', $code, 404);

    echo "Switched on\n";
    $on();
    [$code, $body] = $get('api/search/query.php?q=' . $W, $analyst);
    $d = json_decode($body, true) ?: [];
    check('on_endpoint_returns_groups', [$code, !empty($d['success']), ($d['groups'][0]['results'][0]['link'] ?? '') !== ''], [200, true, true]);
    check('...and says whether the index is current', array_key_exists('index_current', $d), true);
    [$code, $body] = $get('api/search/query.php?q[]=' . $W, $analyst);
    check('an_array_q_is_no_words_not_a_php_warning', [json_decode($body, true) !== null, str_contains($body, 'Array to string')], [true, false]);
    [$code, $body] = $get('search/?q[]=' . $W, $analyst);
    check('...on the page too', [$code, str_contains($body, 'Array to string')], [200, false]);
    [$code, $body] = $get('search/?q=' . $W, $analyst);
    check('the page loads', [$code, str_contains($body, 'id="gs-input"')], [200, true]);
    check('...with the query in the box, escaped', str_contains($body, 'value="' . $W . '"'), true);
    [, $body] = $get('search/?q=' . urlencode('"><script>x</script>'), $analyst);
    check('...a hostile query is escaped', str_contains($body, '"><script>x</script>'), false);
    $ch = curl_init("$base/api/search/query.php?q=" . $W);   // no cookie at all
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
    $body = (string)curl_exec($ch);
    check('no_session_no_results', [in_array((int)curl_getinfo($ch, CURLINFO_HTTP_CODE), [401, 403], true), str_contains($body, '"groups"')], [true, false]);
    [$code, $body] = $get('api/search/query.php?q=' . $W, 0);
    check('a session without an analyst, no results', str_contains($body, '"groups"'), false);

    echo "Picker data\n";
    $pd = globalSearchPickerData($conn, $analyst);
    check('groups in display order', array_column($pd['groups'], 'key'), array_values(array_intersect(SEARCH_KEYWORD_GROUPS, array_column($pd['groups'], 'key'))));
    if (isMultiTenant($conn)) {
        check('multi-company: companies listed', [$pd['multi_company'], in_array($f['tenant_name']['A'], array_column($pd['companies'], 'name'), true)], [true, true]);
        $pa = globalSearchPickerData($conn, $f['analyst']['onlyA']);
        check('...only those the analyst can access', in_array($f['tenant_name']['B'], array_column($pa['companies'], 'name'), true), false);
    } else {
        check('picker_data_single_company', [$pd['companies'], $pd['multi_company']], [[], false]);
    }

    echo "Preview badges (D8)\n";
    [, $body] = $get('search/?q=' . $W, $analyst);
    check('results_page_loads_the_previews', [str_contains($body, 'record-preview.js?v='), str_contains($body, 'record-preview.css?v=')], [true, true]);
    $js = (string)file_get_contents(__DIR__ . '/../assets/js/global-search.js');
    check('...and each row asks for a badge', str_contains($js, 'FreeITSMPreview.badge('), true);
    check('...naming an article as the preview names it', str_contains($js, "kb_article: 'knowledge_article'"), true);

    echo "Home page: the box has its own tick (D7)\n";
    $off();
    $box(false);
    [, $body] = $get('index.php', $analyst);
    check('landing_box_absent_when_off', str_contains($body, 'id="gs-landing"'), false);
    check('...and no picker data on the page', str_contains($body, 'window.GS_DATA'), false);
    check('...and no palette', str_contains($body, 'command-palette.js?v='), false);
    $box(true);
    [, $body] = $get('index.php', $analyst);
    check('home_box_ticked_but_search_off_shows_nothing', [str_contains($body, 'id="gs-landing"'), str_contains($body, 'command-palette.js?v=')], [false, false]);
    $on();
    $conn->exec("DELETE FROM system_settings WHERE setting_key = '" . GLOBAL_SEARCH_HOME_BOX_SETTING . "'");
    [, $body] = $get('index.php', $analyst);
    check('home_box_unset_means_no_box', str_contains($body, 'id="gs-landing"'), false);
    check('...but Ctrl-K works on the home page', str_contains($body, 'command-palette.js?v='), true);
    $box(false);
    [, $body] = $get('index.php', $analyst);
    check('home_box_off_means_no_box', [str_contains($body, 'id="gs-landing"'), str_contains($body, 'window.GS_DATA')], [false, false]);
    $box(true);
    [, $body] = $get('index.php', $analyst);
    check('landing_box_present_when_on_and_ticked', str_contains($body, 'id="gs-landing"'), true);
    check('...with the pickers loaded', str_contains($body, 'search-box.js?v='), true);
    if (!isMultiTenant($conn)) {
        check('landing_has_no_company_data_single_company', str_contains($body, '"multi_company":false'), true);
    } else {
        echo "  skip landing_has_no_company_data_single_company (multi-company install)\n";
    }

    echo "System -> Search saves the tick only while the search is on\n";
    // An administrator of its own (the shared fixtures make none), removed in finally.
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants)
                    VALUES (?, '!', 'ZZgs admin', ?, 1, 1, 1, 1)")
         ->execute([$W . 'admin' . bin2hex(random_bytes(3)), $W . 'admin@example.invalid']);
    $admin = $adminId = (int)$conn->lastInsertId();
    [, $body] = $get('api/system/global_search_settings.php', $admin, ['action' => 'save', 'enabled' => false, 'home_box' => false]);
    $d = json_decode($body, true) ?: [];
    check('saving_with_search_off_keeps_the_tick', [$d['success'] ?? null, $d['enabled'] ?? null, $d['home_box'] ?? null], [true, false, true]);
    [, $body] = $get('api/system/global_search_settings.php', $admin, ['action' => 'save', 'enabled' => true, 'home_box' => false]);
    $d = json_decode($body, true) ?: [];
    check('...and changes it while on', [$d['enabled'] ?? null, $d['home_box'] ?? null], [true, false]);
    [, $body] = $get('api/system/global_search_settings.php', $admin, ['action' => 'save', 'enabled' => true, 'home_box' => true]);
    check('...both ways', (json_decode($body, true) ?: [])['home_box'] ?? null, true);
    [, $body] = $get('api/system/global_search_settings.php', $f['analyst']['onlyA'], ['action' => 'save', 'enabled' => true, 'home_box' => false]);
    check('a non-administrator cannot change it', globalSearchSettingGet($conn, GLOBAL_SEARCH_HOME_BOX_SETTING), '1');
    [, $body] = $get('api/system/global_search_settings.php?action=save&enabled=0', $admin);
    check('a GET never saves', globalSearchEnabled($conn), true);

    echo "An analyst with none of the modules it covers is not offered it\n";
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants)
                    VALUES (?, '!', 'ZZgs nomodules', ?, 1, 0, 0, 1)")
         ->execute([$W . 'nomod' . bin2hex(random_bytes(3)), $W . 'nomod@example.invalid']);
    $noModId = (int)$conn->lastInsertId();
    check('not_available_without_a_covered_module', globalSearchAvailableFor($conn, $noModId), false);
    check('POSITIVE CONTROL: available to an analyst with modules', globalSearchAvailableFor($conn, $analyst), true);
    [$code, , $loc] = $get('search/?q=' . $W, $noModId);
    check('...the results page sends them home', [$code, $loc !== null && !str_contains($loc, 'search')], [302, true]);
    [, $body] = $get('index.php', $noModId);
    check('...no palette row on the home page', str_contains($body, 'window.CP_GLOBAL_SEARCH = true'), false);

    echo "A save that names only the home box leaves the switch alone\n";
    [, $body] = $get('api/system/global_search_settings.php', $admin, ['action' => 'save', 'home_box' => false]);
    $d = json_decode($body, true) ?: [];
    check('partial_save_keeps_global_search_on', [$d['enabled'] ?? null, $d['home_box'] ?? null], [true, false]);

    echo "Ctrl-K\n";
    $off();
    [, $body] = $get('tickets/', $analyst);
    check('palette_flag_false_when_off', str_contains($body, 'window.CP_GLOBAL_SEARCH = false'), true);
    $on();
    [, $body] = $get('tickets/', $analyst);
    check('palette_flag_true_when_on', str_contains($body, 'window.CP_GLOBAL_SEARCH = true'), true);
    [, $body] = $get('index.php', $analyst);
    check('landing_loads_palette', str_contains($body, 'command-palette.js?v='), true);

    echo "Ctrl-K content results are unchanged by the record types\n";
    // A ticket whose only match is a message, and eight tasks that match more
    // strongly. The palette asks for its handful of content hits; record rows
    // must not take those places (with Global Search off, as after an upgrade).
    $off();
    $conn->prepare("INSERT INTO tickets (ticket_number, subject, tenant_id, created_datetime) VALUES (?, 'ZZgs palette ticket', NULL, UTC_TIMESTAMP())")
         ->execute(['ZZGS-' . bin2hex(random_bytes(3))]);
    $pt = (int)$conn->lastInsertId();
    $ptasks = [];
    try {
        searchCorpusUpsert($conn, ['source_type' => SEARCH_SOURCE_EMAIL, 'source_id' => 2140000000 + $pt, 'ticket_id' => $pt,
            'tenant_scope' => SEARCH_SCOPE_DEFAULT, 'title' => 'Re: x', 'body' => 'one zzgspalette mention']);
        for ($i = 0; $i < 8; $i++) {
            $conn->prepare("INSERT INTO tasks (title, description, created_by_id, tenant_id) VALUES (?, ?, ?, NULL)")
                 ->execute(["ZZgs zzgspalette zzgspalette $i", 'zzgspalette zzgspalette zzgspalette', $analyst]);
            $ptasks[] = $tid = (int)$conn->lastInsertId();
            searchIndexRecord($conn, 'task', $tid);
        }
        [, $body] = $get('api/system/global_search.php?q=zzgspalette', $analyst);
        $hits = array_filter(json_decode($body, true)['results'] ?? [], fn($r) => $r['type'] === 'ticket_content' && (int)$r['id'] === $pt);
        check('palette_content_not_crowded_out_by_records', count($hits), 1);
    } finally {
        foreach ($ptasks as $id) { $conn->prepare("DELETE FROM search_documents WHERE source_type = 'task' AND source_id = ?")->execute([$id]); $conn->prepare("DELETE FROM tasks WHERE id = ?")->execute([$id]); }
        $conn->prepare("DELETE FROM search_documents WHERE ticket_id = ?")->execute([$pt]);
        $conn->prepare("DELETE FROM tickets WHERE id = ?")->execute([$pt]);
    }
} finally {
    foreach ($sessions as $s) @unlink($s);
    if (!empty($adminId)) $conn->prepare("DELETE FROM analysts WHERE id = ? AND full_name = 'ZZgs admin'")->execute([$adminId]);
    if (!empty($noModId)) $conn->prepare("DELETE FROM analysts WHERE id = ? AND full_name = 'ZZgs nomodules'")->execute([$noModId]);
    if ($f) gsFixturesDrop($conn, $f);
    foreach ($snaps as $k => $v) {
        $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]);
        if ($v !== null) globalSearchSettingPut($conn, $k, $v);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
