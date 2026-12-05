<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The one-to-one tools added for the voice assistant, stage 1 (5 Dec 2026; wiki
 * Voice-Assistant-Design): my_tickets, sla_watch, ticket_summary, my_approvals - in the
 * shared tool set (includes/mcp/tools.php), so the MCP server has them now and the Talk
 * page will.
 *
 *   FREEITSM_TEST_DATABASE=<test db> FREEITSM_TEST_URL=http://localhost/<install> php tests/mcp-person-tools.php
 *
 * Over ZZ tickets and changes (removed at the end), as a signed-in administrator:
 *   - my_tickets: only open tickets the person OWNS (owner_id), most urgent first; a
 *     confidential one's subject never appears;
 *   - sla_watch (SLAs switched on for the run, on a ZZ 24x7 calendar): breached and due-soon;
 *   - ticket_summary: the header and latest messages/notes; a confidential ticket gives
 *     neither its subject, its requester nor its text; an unknown number is not found;
 *   - my_approvals: changes naming the person as approver, or with their CAB vote missing -
 *     not others';
 *   - and through the real MCP endpoint with a ZZ key: listed, callable, and the project
 *     tools still answer after their company filter moved to the shared mcpCompanySql().
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/warbot/tools.php';
require_once __DIR__ . '/../includes/mcp/tools.php';
require_once __DIR__ . '/../includes/sla.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . json_encode($detail) : '') . "\n"; }
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') { echo "Set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL.\n"; exit(1); }
echo "The one-to-one tools (voice assistant stage 1)\n";

$me    = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$other = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND id <> $me ORDER BY id LIMIT 1")->fetchColumn();
$ctx   = mcpPersonContext($conn, $me);
$tag   = 'ZZMV' . strtoupper(bin2hex(random_bytes(2)));
$made  = ['tickets' => [], 'priority' => 0, 'changes' => [], 'keys' => [], 'calendar' => 0];
$open   = (int)$conn->query("SELECT id FROM ticket_statuses WHERE is_closed = 0 AND COALESCE(pauses_sla, 0) = 0 ORDER BY id LIMIT 1")->fetchColumn();
$closed = (int)$conn->query("SELECT id FROM ticket_statuses WHERE is_closed = 1 ORDER BY id LIMIT 1")->fetchColumn();
$s = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'ticket_ai_confidential'"); $oldPolicy = $s->fetchColumn();
$s = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'sla_enforce_from'"); $oldEnforce = $s->fetchColumn();

try {
    // SLAs on (from yesterday), on a ZZ round-the-clock calendar, so the clock runs whatever the time of day.
    $conn->prepare("INSERT INTO sla_calendars (name, timezone, is_default, is_active) VALUES (?, 'UTC', 0, 1)")->execute(["$tag 24x7"]);
    $cal = $made['calendar'] = (int)$conn->lastInsertId();
    for ($d = 0; $d <= 7; $d++) $conn->prepare("INSERT INTO sla_calendar_hours (calendar_id, weekday, start_time, end_time) VALUES (?, ?, '00:00:00', '23:59:59')")->execute([$cal, $d]);
    $conn->exec("INSERT INTO system_settings (setting_key, setting_value) VALUES ('sla_enforce_from', DATE_FORMAT(UTC_TIMESTAMP() - INTERVAL 1 DAY, '%Y-%m-%d %H:%i:%s'))
                 ON DUPLICATE KEY UPDATE setting_value = DATE_FORMAT(UTC_TIMESTAMP() - INTERVAL 1 DAY, '%Y-%m-%d %H:%i:%s')");
    // A ZZ priority at the top of the list, with a one-hour resolution target.
    $top = (int)$conn->query("SELECT COALESCE(MAX(display_order), 0) + 1 FROM ticket_priorities")->fetchColumn();
    $conn->prepare("INSERT INTO ticket_priorities (name, colour, is_default, display_order, is_active, sla_resolution_minutes, created_datetime) VALUES (?, '#000000', 0, ?, 1, 60, UTC_TIMESTAMP())")
         ->execute(["$tag P1", $top]);
    $p1 = $made['priority'] = (int)$conn->lastInsertId();
    $conn->exec("UPDATE ticket_priorities SET sla_calendar_id = $cal WHERE id = $p1");
    $low = (int)$conn->query("SELECT id FROM ticket_priorities WHERE is_active = 1 AND id <> $p1 ORDER BY display_order LIMIT 1")->fetchColumn();
    $ticket = function (string $n, string $subject, int $owner, int $status, int $prio, string $age, string $sens = 'normal') use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO tickets (ticket_number, subject, status_id, priority_id, owner_id, assigned_analyst_id, sensitivity, created_datetime, updated_datetime)
                        VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP() - INTERVAL $age, UTC_TIMESTAMP() - INTERVAL $age)")
             ->execute(["$tag-$n", "$tag $subject", $status, $prio, $owner, $owner, $sens]);
        return $made['tickets'][] = (int)$conn->lastInsertId();
    };
    $conn->exec("INSERT INTO system_settings (setting_key, setting_value) VALUES ('ticket_ai_confidential', 'block') ON DUPLICATE KEY UPDATE setting_value = 'block'");
    $t1 = $ticket('1', 'VPN down for the sales team', $me, $open, $p1, '3 HOUR');
    $t2 = $ticket('2', 'New starter laptop', $me, $open, $low, '1 HOUR');
    $t3 = $ticket('3', 'Someone else printer', $other ?: $me + 100000, $open, $p1, '1 HOUR');
    $t4 = $ticket('4', 'Closed already', $me, $closed, $p1, '1 HOUR');
    $t5 = $ticket('5', 'Disciplinary matter for Jordan', $me, $open, $low, '1 HOUR', 'confidential');
    $t6 = $ticket('6', 'Email slow for finance', $me, $open, $p1, '10 MINUTE');
    $conn->prepare("INSERT INTO ticket_notes (ticket_id, analyst_id, note_text, is_internal) VALUES (?, ?, 'Restarted the VPN concentrator; waiting on the ISP.', 1)")->execute([$t1, $me]);
    $conn->prepare("INSERT INTO ticket_notes (ticket_id, analyst_id, note_text, is_internal) VALUES (?, ?, 'Sensitive note text here.', 1)")->execute([$t5, $me]);

    echo "\n- my_tickets\n";
    $r = mcpToolMyTickets($conn, ['limit' => 30], $me, $ctx);
    ok('lists my open tickets', str_contains($r, "$tag-1") && str_contains($r, "$tag-2"), $r);
    ok('not someone else\'s, not a closed one', !str_contains($r, "$tag-3") && !str_contains($r, "$tag-4"), $r);
    ok('most urgent first (the top priority before a lower one)', strpos($r, "$tag-1") < strpos($r, "$tag-2"), $r);
    ok('a confidential ticket is listed, but never by its subject', str_contains($r, "$tag-5") && !str_contains($r, 'Disciplinary') && str_contains($r, 'Confidential ticket'), $r);
    $r = mcpToolMyTickets($conn, ['priority' => "$tag P1"], $me, $ctx);
    ok('by priority', str_contains($r, "$tag-1") && !str_contains($r, "$tag-2"), $r);

    echo "\n- sla_watch\n";
    $state = sla_get_state($conn, $t1);
    ok('(the SLA engine is on for the ZZ tickets)', !empty($state['enabled']), $state['reason_disabled'] ?? '');
    $r = mcpToolSlaWatch($conn, ['mine' => true], $me, $ctx);
    ok('a P1 open three hours against a one-hour target: breached', (bool)preg_match('/BREACHED resolution: ' . $tag . '-1 /', $r), $r);
    ok('a P1 open ten minutes: due within the hour', (bool)preg_match('/resolution due in \d+ minutes: ' . $tag . '-6 /', $r), $r);
    ok('my_tickets says the same on the line', str_contains(mcpToolMyTickets($conn, ['limit' => 30], $me, $ctx), 'resolution target breached'));
    ok('...and the P1 owned by someone else is not in "mine"', !str_contains($r, "$tag-3"), $r);

    echo "\n- ticket_summary\n";
    $r = mcpToolTicketSummary($conn, ['ticket' => "$tag-1"], $me, $ctx);
    ok('the header: subject, priority, owner', str_contains($r, 'VPN down for the sales team') && str_contains($r, "$tag P1"), $r);
    ok('...and what has happened (the note)', str_contains($r, 'Restarted the VPN concentrator'), $r);
    $r = mcpToolTicketSummary($conn, ['ticket' => "$tag-5"], $me, $ctx);
    ok('confidential: no subject, no text, says why', !str_contains($r, 'Disciplinary') && !str_contains($r, 'Sensitive note') && str_contains($r, 'confidential'), $r);
    ok('an unknown number is not found', str_contains(mcpToolTicketSummary($conn, ['ticket' => "$tag-99"], $me, $ctx), "can't find"));

    echo "
- a ticket as a person says it
";
    $num = (string)random_int(7000000, 7999999);
    $tr = $ticket('R', 'Ref test', $me, $open, $low, '1 HOUR');
    $conn->prepare('UPDATE tickets SET ticket_number = ? WHERE id = ?')->execute(["ZZREF-000$num", $tr]);
    foreach ([$num, "ticket $num", "#$num", "ZZREF-$num", "ZZREF-000$num"] as $say) {
        ok("\"$say\" finds ZZREF-000$num", str_contains(mcpToolTicketSummary($conn, ['ticket' => $say], $me, $ctx), "ZZREF-000$num \""), $say);
    }
    $tr2 = $ticket('R2', 'Ref twin', $me, $open, $low, '1 HOUR');
    $conn->prepare('UPDATE tickets SET ticket_number = ? WHERE id = ?')->execute(["ZZOTHER-$num", $tr2]);
    $r = mcpToolTicketSummary($conn, ['ticket' => $num], $me, $ctx);
    ok('two tickets ending in the same number: asks which', str_contains($r, 'Which one?') && str_contains($r, "ZZREF-000$num") && str_contains($r, "ZZOTHER-$num"), $r);
    ok('...but the full number still finds just the one', str_contains(mcpToolTicketSummary($conn, ['ticket' => "ZZOTHER-$num"], $me, $ctx), 'Ref twin'));
    ok('ending in the number, not containing it: 1' . $num . ' is not ' . $num, !str_contains(mcpToolTicketSummary($conn, ['ticket' => '1' . $num], $me, $ctx), 'ZZREF'));
    $conn->prepare('UPDATE tickets SET ticket_number = ? WHERE id = ?')->execute(["$tag-R", $tr]);
    $conn->prepare('UPDATE tickets SET ticket_number = ? WHERE id = ?')->execute(["$tag-R2", $tr2]);

    echo "\n- search_knowledge: titles AND text, any order (the Knowledge page's search)\n";
    require_once __DIR__ . '/../includes/search/indexer.php';
    $kw = 'zz' . strtolower(bin2hex(random_bytes(3)));
    $conn->prepare("INSERT INTO knowledge_articles (title, body, author_id, is_published, version, created_datetime, modified_datetime) VALUES (?, ?, ?, 1, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
         ->execute(["$tag Connecting from home", "<p>Make sure your account has $kw gateway rights before you start.</p>", $me]);
    $made['kb'] = (int)$conn->lastInsertId();
    searchIndexArticle($conn, $made['kb']);
    $r = mcpToolSearchKnowledge($conn, ['query' => "gateway $kw"], $me, $ctx);
    ok('words only in the TEXT, in another order, find it - with the line they are in', str_contains($r, "$tag Connecting from home") && str_contains($r, "$kw gateway rights"), $r);
    ok('nothing found says so - titles and text', str_contains(mcpToolSearchKnowledge($conn, ['query' => $kw . 'nothere'], $me, $ctx), 'in its title or its text'));

    echo "\n- read_article: the steps, to walk someone through\n";
    $conn->prepare('UPDATE knowledge_articles SET body = ? WHERE id = ?')->execute(["<h2>Before you start</h2><p>Make sure your account has $kw gateway rights.</p><ol><li>Open the client.</li><li>Choose <strong>Home</strong>.</li><li>Sign in.</li></ol><script>alert(1)</script>", $made['kb']]);
    $r = mcpToolReadArticle($conn, ['article' => (string)$made['kb']], $me, $ctx);
    ok('by number: headings and NUMBERED steps, as plain text', str_contains($r, '## Before you start') && str_contains($r, "1. Open the client.") && str_contains($r, '3. Sign in.') && !str_contains($r, '<') && !str_contains($r, 'alert'), $r);
    ok('by words from its title', str_contains(mcpToolReadArticle($conn, ['article' => "$tag Connecting from home"], $me, $ctx), "#{$made['kb']} "));
    $conn->exec("UPDATE knowledge_articles SET is_published = 0 WHERE id = {$made['kb']}");
    ok('a draft (unpublished) is not read', str_contains(mcpToolReadArticle($conn, ['article' => (string)$made['kb']], $me, $ctx), "can't find"));
    $conn->exec("UPDATE knowledge_articles SET is_published = 1 WHERE id = {$made['kb']}");
    require_once __DIR__ . '/../includes/talk.php';
    ok('Talk links "article N" only when the person may read it', talkArticleLinks($conn, $ctx, "See article {$made['kb']} and article 99999999.") === [['id' => $made['kb']]]);

    echo "\n- my_approvals\n";
    $awaiting = (int)$conn->query("SELECT id FROM change_statuses WHERE stage = 'awaiting' ORDER BY id LIMIT 1")->fetchColumn();
    $change = function (string $title, ?int $approver) use ($conn, $tag, $awaiting, &$made): int {
        $conn->prepare("INSERT INTO changes (title, status_id, approver_id, created_datetime) VALUES (?, ?, ?, UTC_TIMESTAMP())")->execute(["$tag $title", $awaiting, $approver]);
        return $made['changes'][] = (int)$conn->lastInsertId();
    };
    $c1 = $change('Firewall rule for payroll', $me);
    $c2 = $change('Core switch upgrade', $other ?: null);
    $conn->prepare("INSERT INTO change_cab_members (change_id, analyst_id, is_required) VALUES (?, ?, 1)")->execute([$c2, $me]);
    $c3 = $change('Someone else to approve', $other ?: null);
    $r = mcpToolMyApprovals($conn, [], $me, $ctx);
    ok('the change naming me as approver', str_contains($r, 'Firewall rule for payroll') && str_contains($r, 'you are the approver'), $r);
    ok('the change waiting for my CAB vote', str_contains($r, 'Core switch upgrade') && str_contains($r, 'your CAB vote'), $r);
    ok('not a change waiting for someone else', !str_contains($r, 'Someone else to approve'), $r);
    $conn->prepare("UPDATE change_cab_members SET vote = 'Approve', vote_datetime = UTC_TIMESTAMP() WHERE change_id = ? AND analyst_id = ?")->execute([$c2, $me]);
    ok('...and once I have voted, it drops off', !str_contains(mcpToolMyApprovals($conn, [], $me, $ctx), 'Core switch upgrade'));

    echo "\n- through the MCP endpoint\n";
    $k = 'fitsm_' . bin2hex(random_bytes(24));
    $conn->prepare('INSERT INTO api_keys (name, key_prefix, key_hash, analyst_id, permissions, company_ids, created_datetime) VALUES (?, ?, ?, ?, ?, NULL, UTC_TIMESTAMP())')
         ->execute(["$tag key", substr($k, 0, 12), hash('sha256', $k), $me, json_encode(['mcp' => ['read']])]);
    $made['keys'][] = (int)$conn->lastInsertId();
    $rpc = function (string $method, array $params = []) use ($url, $k): array {
        $ch = curl_init("$url/api/mcp/");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]),
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $k, 'Content-Type: application/json', 'Accept: application/json, text/event-stream']]);
        return json_decode((string)curl_exec($ch), true) ?: [];
    };
    $names = array_column($rpc('tools/list')['result']['tools'] ?? [], 'name');
    ok('the four tools are listed', !array_diff(['my_tickets', 'sla_watch', 'ticket_summary', 'my_approvals'], $names), $names);
    $r = $rpc('tools/call', ['name' => 'my_tickets', 'arguments' => ['limit' => 30]]);
    ok('my_tickets answers over MCP', str_contains($r['result']['content'][0]['text'] ?? '', "$tag-1"), $r);
    $r = $rpc('tools/call', ['name' => 'ticket_summary', 'arguments' => ['ticket' => "$tag-1"]]);
    $txt = $r['result']['content'][0]['text'] ?? '';
    ok('a key without "ticket text": the header, but no messages or notes', str_contains($txt, 'VPN down for the sales team') && !str_contains($txt, 'Restarted the VPN') && str_contains($txt, '"ticket_text" permission'), $txt);
    $conn->prepare('UPDATE api_keys SET permissions = ? WHERE id = ?')->execute([json_encode(['mcp' => ['read', 'ticket_text']]), end($made['keys'])]);
    $r = $rpc('tools/call', ['name' => 'ticket_summary', 'arguments' => ['ticket' => "$tag-1"]]);
    ok('...with it ticked: the note too', str_contains($r['result']['content'][0]['text'] ?? '', 'Restarted the VPN'), $r);
    $r = $rpc('tools/call', ['name' => 'list_projects', 'arguments' => []]);
    ok('list_projects still answers (shared company filter)', isset($r['result']['content'][0]['text']) && empty($r['result']['isError']), $r);
} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    if ($oldEnforce === false) $conn->exec("DELETE FROM system_settings WHERE setting_key = 'sla_enforce_from'");
    else $conn->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = 'sla_enforce_from'")->execute([$oldEnforce]);
    if ($oldPolicy === false) $conn->exec("DELETE FROM system_settings WHERE setting_key = 'ticket_ai_confidential'");
    else $conn->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = 'ticket_ai_confidential'")->execute([$oldPolicy]);
    foreach ($made['keys'] as $id) { foreach (['api_key_activity', 'api_request_log'] as $tb) { try { $conn->exec("DELETE FROM $tb WHERE api_key_id = $id"); } catch (Throwable $e) {} } $conn->exec("DELETE FROM api_keys WHERE id = $id"); }
    foreach ($made['changes'] as $id) { $conn->exec("DELETE FROM change_cab_members WHERE change_id = $id"); try { $conn->exec("DELETE FROM change_audit WHERE change_id = $id"); } catch (Throwable $e) {} $conn->exec("DELETE FROM changes WHERE id = $id"); }
    foreach ($made['tickets'] as $id) { foreach (['ticket_notes', 'ticket_audit'] as $tb) { try { $conn->exec("DELETE FROM $tb WHERE ticket_id = $id"); } catch (Throwable $e) {} } $conn->exec("DELETE FROM tickets WHERE id = $id"); }
    if (!empty($made['kb'])) {
        try { $conn->prepare('DELETE FROM search_documents WHERE source_type = ? AND source_id = ?')->execute([SEARCH_SOURCE_KB_ARTICLE, $made['kb']]); } catch (Throwable $e) {}
        foreach (['knowledge_article_versions', 'knowledge_audit', 'knowledge_article_tags'] as $tb) { try { $conn->exec("DELETE FROM $tb WHERE article_id = {$made['kb']}"); } catch (Throwable $e) {} }
        $conn->exec("DELETE FROM knowledge_articles WHERE id = {$made['kb']}");
    }
    if ($made['priority']) $conn->exec("DELETE FROM ticket_priorities WHERE id = {$made['priority']}");
    if ($made['calendar']) { $conn->exec("DELETE FROM sla_calendar_hours WHERE calendar_id = {$made['calendar']}"); $conn->exec("DELETE FROM sla_calendars WHERE id = {$made['calendar']}"); }
    ok('everything it made is gone again', (int)$conn->query("SELECT COUNT(*) FROM tickets WHERE ticket_number LIKE '$tag%'")->fetchColumn() === 0
        && (int)$conn->query("SELECT COUNT(*) FROM changes WHERE title LIKE '$tag%'")->fetchColumn() === 0);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
