<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Major incidents through the REST API, over the real web server: the lookup lists, declare (on a
 * new ticket and on an existing one), list and search, read, change the summary and meeting link,
 * add an update, give and take a role, resolve (refused while a required role is empty) and stand
 * down - and the permissions: a read-only key cannot write, a key without major_incidents cannot
 * read, and a key for another company gets 404s (the ticket's company is the major incident's).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/api-major-incidents.php
 *
 * TRAP: declaring runs the workflow engine on its OWN connection, so this cannot be a transaction -
 * ZZ API keys, tickets and major incidents, all removed in finally.
 */
chdir(__DIR__ . '/..');
$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void { global $pass, $fail; echo ($ok ? '  [PASS] ' : '  [FAIL] ') . $what . ($ok || $detail === '' ? '' : "  <- " . substr($detail, 0, 400)) . "\n"; $ok ? $pass++ : $fail++; }
$expected = getenv('FREEITSM_TEST_DATABASE');
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if (!$expected || !$base) { echo "(skipped: set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL)\n"; exit(0); }
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/services/major_incidents.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: config.php does not use $expected)\n"; exit(0); }
if (!MajorIncidentsService::ready($conn)) { echo "(skipped: run Database Verification first)\n"; exit(0); }

$tag = 'ZZAM' . bin2hex(random_bytes(2));
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$rest = function (string $method, string $path, string $key, ?array $body = null) use ($base): array {
    [$p, $q] = array_pad(explode('?', $path, 2), 2, '');
    $ch = curl_init("$base/api/v1/index.php?path=" . rawurlencode($p) . ($q !== '' ? '&' . $q : ''));
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method,
          CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Content-Type: application/json']];
    if ($body !== null) $o[CURLOPT_POSTFIELDS] = json_encode($body);
    curl_setopt_array($ch, $o);
    $raw = (string)curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($raw, true) ?: ['raw' => substr($raw, 0, 300)]];
};
$keys = []; $mis = []; $tickets = []; $roles = []; $otherTenant = 0;
$mkKey = function (string $name, array $perms, ?array $companies = null) use ($conn, $admin, &$keys): string {
    $key = 'fitsm_' . bin2hex(random_bytes(24));
    $conn->prepare('INSERT INTO api_keys (name, key_prefix, key_hash, analyst_id, permissions, company_ids, created_datetime) VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())')
         ->execute([$name, substr($key, 0, 12), hash('sha256', $key), $admin, json_encode($perms), $companies === null ? null : json_encode($companies)]);
    $keys[] = (int)$conn->lastInsertId();
    return $key;
};

try {
    $full = $mkKey("$tag full", ['major_incidents' => ['read', 'create', 'update']]);
    $read = $mkKey("$tag read", ['major_incidents' => ['read']]);
    $none = $mkKey("$tag none", ['tickets' => ['read']]);

    echo "Lists\n";
    [$st, $j] = $rest('GET', '/major-incident-roles', $read);
    $mgrRole = array_values(array_filter($j['data'] ?? [], fn($r) => $r['is_manager']))[0] ?? null;
    check('GET /major-incident-roles, the manager first', $st === 200 && $mgrRole && ($j['data'][0]['is_manager'] ?? false) === true, json_encode($j));
    [$st, $j] = $rest('GET', '/major-incident-criteria', $read);
    $crit = (int)($j['data'][0]['id'] ?? 0);
    check('GET /major-incident-criteria', $st === 200 && $crit > 0, json_encode($j));
    [$st] = $rest('GET', '/major-incidents', $none);
    check('a key without major_incidents cannot list (403)', $st === 403);

    echo "Declare\n";
    [$st, $j] = $rest('POST', '/major-incidents', $read, ['new_ticket' => ['subject' => "$tag nope"]]);
    check('a read-only key cannot declare (403)', $st === 403, json_encode($j));
    [$st, $j] = $rest('POST', '/major-incidents', $full, ['new_ticket' => ['subject' => "$tag email down", 'requester_email' => strtolower("$tag@example.invalid")],
                                                           'criteria_ids' => [$crit], 'summary' => 'Email down for everyone', 'meeting_link' => 'https://meet.example.com/zz']);
    $id = (int)($j['data']['id'] ?? 0);
    if ($id) { $mis[] = $id; $tickets[] = (int)$j['data']['ticket']['id']; }
    check('POST /major-incidents on a new ticket (201): live, its reference, the link, the manager', $st === 201 && ($j['data']['status'] ?? '') === 'active'
        && ($j['data']['reference'] ?? '') === MajorIncidentsService::reference($id) && ($j['data']['meeting_link'] ?? '') === 'https://meet.example.com/zz'
        && ($j['data']['manager'] ?? '') !== '' && count($j['data']['criteria_met'] ?? []) === 1, json_encode($j));
    $ticketId = (int)($j['data']['ticket']['id'] ?? 0);
    [$st, $j] = $rest('POST', '/major-incidents', $full, ['ticket_id' => $ticketId]);
    check('a second live one on the same ticket is refused (409 already_major)', $st === 409 && ($j['error']['code'] ?? '') === 'already_major', json_encode($j));
    [$st, $j] = $rest('POST', '/major-incidents', $full, []);
    check('neither ticket_id nor new_ticket (422)', $st === 422);
    [$st, $j] = $rest('POST', '/major-incidents', $full, ['ticket_id' => 999999999]);
    check('a ticket that does not exist is a 404', $st === 404);

    echo "Read and list\n";
    [$st, $j] = $rest('GET', "/major-incidents/$id", $read);
    check('GET /major-incidents/{id}: roles, criteria, timeline', $st === 200 && count($j['data']['roles'] ?? []) >= 1 && ($j['data']['timeline'][0]['event'] ?? '') === 'declared', json_encode($j));
    [$st, $j] = $rest('GET', '/major-incidents?q=' . urlencode(MajorIncidentsService::reference($id)), $read);
    check('GET /major-incidents?q=MI-nnnn finds it', $st === 200 && in_array($id, array_column($j['data'] ?? [], 'id'), true) && isset($j['meta']['total']), json_encode($j));
    [$st, $j] = $rest('GET', '/major-incidents?status=active&q=' . urlencode($tag), $read);
    check('?status=active', $st === 200 && in_array($id, array_column($j['data'] ?? [], 'id'), true));
    [$st] = $rest('GET', '/major-incidents?status=nope', $read);
    check('a status that is not one is a 400', $st === 400);
    [$st] = $rest('GET', '/major-incidents/999999999', $read);
    check('one that does not exist is a 404', $st === 404);

    echo "Run it\n";
    [$st, $j] = $rest('PATCH', "/major-incidents/$id", $read, ['summary' => 'x']);
    check('a read-only key cannot change it (403)', $st === 403);
    [$st, $j] = $rest('PATCH', "/major-incidents/$id", $full, ['summary' => 'Email down - supplier engaged']);
    check('PATCH changes the summary', $st === 200 && ($j['data']['summary'] ?? '') === 'Email down - supplier engaged', json_encode($j));
    [$st, $j] = $rest('PATCH', "/major-incidents/$id", $full, ['meeting_link' => 'javascript:alert(1)']);
    check('...and refuses a meeting link that is not http(s) (422)', $st === 422, json_encode($j));
    [$st, $j] = $rest('POST', "/major-incidents/$id/updates", $full, ['text' => 'Supplier confirms the outage']);
    $last = end($j['data']['timeline']);
    check('POST /updates adds a line to the timeline (201)', $st === 201 && ($last['event'] ?? '') === 'update' && ($last['detail'] ?? '') === 'Supplier confirms the outage', json_encode($j));
    // A required role nobody holds stops Resolve.
    $conn->prepare("INSERT INTO major_incident_roles (name, is_manager, is_required, is_active, display_order) VALUES (?, 0, 1, 1, 990)")->execute(["$tag scribe"]);
    $roles[] = $scribe = (int)$conn->lastInsertId();
    [$st, $j] = $rest('POST', "/major-incidents/$id/resolve", $full, []);
    check('resolve is refused while a required role is empty (422 roles_missing)', $st === 422 && ($j['error']['code'] ?? '') === 'roles_missing', json_encode($j));
    [$st, $j] = $rest('PUT', "/major-incidents/$id/roles/$scribe", $full, ['analyst_id' => $admin]);
    $held = array_values(array_filter($j['data']['roles'] ?? [], fn($r) => $r['id'] === $scribe))[0] ?? null;
    check('PUT /roles/{role_id} gives the role', $st === 200 && ($held['holder']['analyst_id'] ?? 0) === $admin, json_encode($j));
    [$st, $j] = $rest('PUT', "/major-incidents/$id/roles/" . (int)$mgrRole['id'], $full, ['analyst_id' => null]);
    check('...and the manager role cannot be emptied (422)', $st === 422, json_encode($j));
    [$st, $j] = $rest('POST', "/major-incidents/$id/resolve", $full, ['note' => 'Supplier fixed the relay']);
    check('once held, it resolves', $st === 200 && ($j['data']['status'] ?? '') === 'resolved' && ($j['data']['ended_at'] ?? null) !== null, json_encode($j));
    [$st, $j] = $rest('POST', "/major-incidents/$id/updates", $full, ['text' => 'late']);
    check('an ended one cannot be changed (422 not_active)', $st === 422, json_encode($j));

    echo "Stand down, on the existing ticket\n";
    [$st, $j] = $rest('POST', '/major-incidents', $full, ['ticket_id' => $ticketId, 'summary' => 'Looked bad']);
    $id2 = (int)($j['data']['id'] ?? 0);
    if ($id2) $mis[] = $id2;
    check('declared again on the ticket whose major incident ended', $st === 201 && $id2 > $id, json_encode($j));
    [$st] = $rest('POST', "/major-incidents/$id2/stand-down", $full, ['reason' => ' ']);
    check('standing down needs a reason (422)', $st === 422);
    [$st, $j] = $rest('POST', "/major-incidents/$id2/stand-down", $full, ['reason' => 'Only one user affected']);
    check('stood down, with the reason', $st === 200 && ($j['data']['status'] ?? '') === 'stood_down' && ($j['data']['stood_down_reason'] ?? '') === 'Only one user affected', json_encode($j));

    echo "Companies\n";
    $conn->prepare("INSERT INTO tenants (name) VALUES (?)")->execute(["$tag company"]);
    $otherTenant = (int)$conn->lastInsertId();
    $elsewhere = $mkKey("$tag elsewhere", ['major_incidents' => ['read', 'update']], [$otherTenant]);
    [$st] = $rest('GET', "/major-incidents/$id", $elsewhere);
    check('a key for another company cannot read it (404)', $st === 404);
    [$st, $j] = $rest('GET', '/major-incidents?q=' . urlencode($tag), $elsewhere);
    check('...nor find it in the list', $st === 200 && !in_array($id, array_column($j['data'] ?? [], 'id'), true), json_encode($j));
    [$st] = $rest('POST', "/major-incidents/$id2/updates", $elsewhere, ['text' => 'x']);
    check('...nor write to it (404, not 403 - ids cannot be probed)', $st === 404);
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $in = fn(array $ids) => implode(',', array_map('intval', $ids ?: [0]));
    $m = $in($mis);
    $conn->exec("DELETE FROM notifications WHERE entity_type = 'major_incident' AND entity_id IN ($m)");
    foreach (['major_incident_events', 'major_incident_role_holders', 'major_incident_criteria_met'] as $tb) $conn->exec("DELETE FROM $tb WHERE major_incident_id IN ($m)");
    // Stage 5: the playbook may have opened a War Room channel on declare - it goes with them.
    try {
        $chs = implode(',', array_map('intval', $conn->query("SELECT warroom_channel_id FROM major_incidents WHERE id IN ($m) AND warroom_channel_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN)) ?: [0]);
        foreach (['warroom_messages', 'warroom_channel_members', 'warroom_reads', 'warroom_read_marks', 'warroom_presence'] as $tb) { try { $conn->exec("DELETE FROM $tb WHERE channel_id IN ($chs)"); } catch (Throwable $e) {} }
        $conn->exec("DELETE FROM warroom_channels WHERE id IN ($chs)");
        foreach (['major_incident_stage_checks', 'major_incident_comms'] as $tb) { try { $conn->exec("DELETE FROM $tb WHERE major_incident_id IN ($m)"); } catch (Throwable $e) {} }
    } catch (Throwable $e) { /* before stage 3 / 5 columns */ }
    $conn->exec("DELETE FROM major_incidents WHERE id IN ($m)");
    $conn->exec('DELETE FROM major_incident_roles WHERE id IN (' . $in($roles) . ')');
    $tk = $in($tickets);
    foreach (['emails', 'ticket_notes', 'ticket_audit', 'ticket_number_history', 'ticket_watchers', 'ticket_time_entries'] as $tb) {
        try { $conn->exec("DELETE FROM $tb WHERE ticket_id IN ($tk)"); } catch (Throwable $e) {}
    }
    $conn->exec("DELETE FROM tickets WHERE id IN ($tk)");
    $conn->exec("DELETE FROM users WHERE email LIKE " . $conn->quote(strtolower("$tag%")));
    $conn->exec('DELETE FROM api_keys WHERE id IN (' . $in($keys) . ')');
    try { $conn->exec('DELETE FROM api_request_log WHERE api_key_id IN (' . $in($keys) . ')'); } catch (Throwable $e) {}
    if ($otherTenant) $conn->exec("DELETE FROM tenants WHERE id = $otherTenant");
    $left = (int)$conn->query("SELECT COUNT(*) FROM tickets WHERE subject LIKE " . $conn->quote("$tag%"))->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM major_incidents WHERE id IN ($m)")->fetchColumn();
    check('nothing left behind', $left === 0, "$left rows");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
