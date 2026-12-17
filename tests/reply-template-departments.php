<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Reply templates for departments (GH #565) and suggestions (GH #564), through the real
 * endpoints with forged sessions.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest php tests/reply-template-departments.php
 *   (run from the test install's folder - config.php there points at the throwaway database)
 *
 *  1. Shown on: a shared template saved with departments keeps them; a save that leaves
 *     department_ids out keeps them too; [] = every ticket; an unknown id is dropped.
 *  2. The reply window learns the ticket's department (ticket_id=...).
 *  3. Suggest: only your own template, once while pending; deciding needs Manage the shared
 *     reply templates; the deciders get a bell.
 *  4. Accept makes a NEW shared template with the edited wording and departments, keeps the
 *     private copy, tells the analyst; a second Accept is refused.
 *  5. Decline keeps the reason and tells the analyst; both show under Recently decided.
 *  6. Deleting a shared template removes its department links (no FK on upgraded installs).
 *
 * @wiki Canned-Responses-Developer-Guide
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';

$pass = 0; $fail = 0;
/** Prints one PASS or FAIL line and counts it. */
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 300) : '') . "\n"; }
}

echo "\nReply templates for departments, and suggestions\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes ZZ rows.\n");
$url = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if ($url === '') exit("Set FREEITSM_TEST_URL (e.g. http://localhost/freeitsm-prtest).\n");
try { $conn->query('SELECT 1 FROM ticket_reply_template_suggestions LIMIT 0'); } catch (Throwable) { exit("Run Database Verification first.\n"); }
$sessDir = rtrim(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp', '/');

$tag   = 'ZZrtd' . bin2hex(random_bytes(3));
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$made  = ['depts' => [], 'templates' => [], 'tickets' => [], 'analysts' => [], 'sessions' => []];

/** A forged session for an analyst; returns a caller for GET (null body) and POST. */
function caller(string $url, string $sessDir, int $analystId, bool $isAdmin, array &$made): callable {
    $sid = 'zzrtd' . bin2hex(random_bytes(6));
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $analystId . ';analyst_name|s:2:"zz";is_admin|i:' . ($isAdmin ? 1 : 0) . ';csrf_token|s:64:"' . str_repeat('a', 64) . '";');
    $made['sessions'][] = "$sessDir/sess_$sid";
    return function (string $path, ?array $body = null) use ($url, $sid): array {
        $ch = curl_init("$url/$path");
        $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => 'PHPSESSID=' . $sid, CURLOPT_TIMEOUT => 30];
        if ($body !== null) {
            $opts += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body),
                      CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . str_repeat('a', 64)]];
        }
        curl_setopt_array($ch, $opts);
        $b = (string)curl_exec($ch);
        return json_decode($b, true) ?: ['raw' => substr($b, 0, 300)];
    };
}
$links = function (int $tplId) use ($conn): array {
    $s = $conn->prepare('SELECT department_id FROM ticket_reply_template_departments WHERE template_id = ? ORDER BY department_id');
    $s->execute([$tplId]);
    return array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
};
$bell = function (int $to, string $type, int $entityId) use ($conn): bool {
    $s = $conn->prepare('SELECT COUNT(*) FROM notifications WHERE analyst_id = ? AND event_type = ? AND entity_id = ?');
    $s->execute([$to, $type, $entityId]);
    return (int)$s->fetchColumn() > 0;
};

try {
    // Fixtures: two departments, a ticket in the first, and a plain analyst (no roles).
    foreach (['A', 'B'] as $x) {
        $conn->prepare('INSERT INTO departments (name, is_active, display_order) VALUES (?, 1, 999)')->execute(["$tag dept $x"]);
        $made['depts'][] = (int)$conn->lastInsertId();
    }
    [$d1, $d2] = $made['depts'];
    $conn->prepare("INSERT INTO tickets (ticket_number, subject, department_id, created_datetime) VALUES (?, ?, ?, UTC_TIMESTAMP())")
         ->execute([strtoupper($tag), "$tag ticket", $d1]);
    $ticket = (int)$conn->lastInsertId(); $made['tickets'][] = $ticket;
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants) VALUES (?, '!', ?, ?, 1, 0, 1, 1)")
         ->execute(["$tag-plain", "$tag Plain", "$tag@example.invalid"]);
    $plain = (int)$conn->lastInsertId(); $made['analysts'][] = $plain;

    $A = caller($url, $sessDir, $admin, true, $made);
    $P = caller($url, $sessDir, $plain, false, $made);

    echo "\n1. Shown on\n";
    $r = $A('api/tickets/save_reply_template.php', ['name' => "$tag shared", 'body' => '<p>Hello</p>', 'scope' => 'shared', 'department_ids' => [$d1]]);
    $shared = (int)($r['id'] ?? 0); if ($shared) $made['templates'][] = $shared;
    ok('saved with a department', $shared > 0 && $links($shared) === [$d1], $r);
    $r = $A('api/tickets/save_reply_template.php', ['id' => $shared, 'name' => "$tag shared", 'body' => '<p>Hello again</p>', 'scope' => 'shared']);
    ok('a save without department_ids keeps them', ($r['success'] ?? false) && $links($shared) === [$d1], $links($shared));
    $A('api/tickets/save_reply_template.php', ['id' => $shared, 'name' => "$tag shared", 'body' => '<p>x</p>', 'scope' => 'shared', 'department_ids' => []]);
    ok('[] = every ticket (no rows)', $links($shared) === []);
    $A('api/tickets/save_reply_template.php', ['id' => $shared, 'name' => "$tag shared", 'body' => '<p>x</p>', 'scope' => 'shared', 'department_ids' => [$d1, 999999999, 'x']]);
    ok('an unknown department id is dropped', $links($shared) === [$d1], $links($shared));
    $g = $A('api/tickets/get_reply_templates.php?all=1');
    $row = array_values(array_filter($g['templates'] ?? [], fn($t) => (int)$t['id'] === $shared))[0] ?? [];
    ok('the list carries department_ids', ($row['department_ids'] ?? null) === [$d1], $row);
    ok('...and the departments, ready flags', !empty($g['departments']) && ($g['departments_ready'] ?? false) && ($g['suggestions_ready'] ?? false));

    echo "\n2. The ticket's department\n";
    $g = $A("api/tickets/get_reply_templates.php?ticket_id=$ticket");
    ok('ticket_id answers its department', ($g['ticket_department_id'] ?? null) === $d1, $g['ticket_department_id'] ?? null);
    $g = $A('api/tickets/get_reply_templates.php?ticket_id=999999999');
    ok('a ticket that does not exist answers null', array_key_exists('ticket_department_id', $g) && $g['ticket_department_id'] === null);

    echo "\n3. Suggest\n";
    $r = $P('api/tickets/save_reply_template.php', ['name' => "$tag mine", 'body' => '<p>VPN steps</p>', 'scope' => 'mine']);
    $mine = (int)($r['id'] ?? 0); if ($mine) $made['templates'][] = $mine;
    ok('the plain analyst saves a private template', $mine > 0, $r);
    $r = $P('api/tickets/reply_template_suggestions.php', ['action' => 'suggest', 'template_id' => $shared, 'department_ids' => [], 'note' => '']);
    ok('suggesting somebody else\'s (a shared) template is refused', ($r['code'] ?? '') === 'not_yours', $r);
    $r = $P('api/tickets/reply_template_suggestions.php', ['action' => 'suggest', 'template_id' => $mine, 'department_ids' => [$d2], 'note' => "$tag every VPN ticket"]);
    $s1 = (int)($r['id'] ?? 0);
    ok('suggesting your own works', $s1 > 0, $r);
    $r = $P('api/tickets/reply_template_suggestions.php', ['action' => 'suggest', 'template_id' => $mine, 'department_ids' => [], 'note' => '']);
    ok('a second suggestion while one is pending is refused', ($r['code'] ?? '') === 'already_pending', $r);
    $g = $P('api/tickets/get_reply_templates.php');
    $row = array_values(array_filter($g['templates'] ?? [], fn($t) => (int)$t['id'] === $mine))[0] ?? [];
    ok('the reply window marks it Suggested', ($row['suggested'] ?? false) === true, $row);
    ok('the deciders get a bell', $bell($admin, 'reply_template.suggested', $s1));
    $r = $P('api/tickets/reply_template_suggestions.php?view=pending');
    ok('the list needs the permission', ($r['success'] ?? true) === false, $r);
    $r = $P('api/tickets/reply_template_suggestions.php', ['action' => 'accept', 'id' => $s1, 'name' => 'x', 'body' => '<p>x</p>', 'department_ids' => []]);
    ok('accepting needs the permission', ($r['success'] ?? true) === false && $conn->query("SELECT status FROM ticket_reply_template_suggestions WHERE id = $s1")->fetchColumn() === 'pending', $r);
    $r = $A('api/tickets/reply_template_suggestions.php?view=pending');
    $row = array_values(array_filter($r['suggestions'] ?? [], fn($s) => (int)$s['id'] === $s1))[0] ?? [];
    ok('a decider sees it, with who, note and departments', ($row['suggested_by_name'] ?? '') === "$tag Plain" && ($row['note'] ?? '') === "$tag every VPN ticket" && ($row['department_ids'] ?? null) === [$d2], $row);

    echo "\n4. Accept\n";
    $r = $A('api/tickets/reply_template_suggestions.php', ['action' => 'accept', 'id' => $s1, 'name' => "$tag VPN (edited)", 'body' => '<p>VPN steps, edited</p>', 'department_ids' => [$d1, $d2]]);
    $newTpl = (int)($r['template_id'] ?? 0); if ($newTpl) $made['templates'][] = $newTpl;
    ok('accept creates a shared template', $newTpl > 0 && $conn->query("SELECT analyst_id IS NULL FROM ticket_reply_templates WHERE id = $newTpl")->fetchColumn() == 1, $r);
    ok('...with the edited wording', $conn->query("SELECT CONCAT(name, '|', body) FROM ticket_reply_templates WHERE id = $newTpl")->fetchColumn() === "$tag VPN (edited)|<p>VPN steps, edited</p>");
    ok('...and the chosen departments', $links($newTpl) === [$d1, $d2], $links($newTpl));
    ok('the private copy is kept', (int)$conn->query("SELECT COUNT(*) FROM ticket_reply_templates WHERE id = $mine AND analyst_id = $plain")->fetchColumn() === 1);
    ok('the suggestion is accepted, by whom, linked', $conn->query("SELECT CONCAT(status, '|', decided_by, '|', shared_template_id) FROM ticket_reply_template_suggestions WHERE id = $s1")->fetchColumn() === "accepted|$admin|$newTpl");
    ok('the analyst gets a bell', $bell($plain, 'reply_template.decided', $s1));
    $r = $A('api/tickets/reply_template_suggestions.php', ['action' => 'accept', 'id' => $s1, 'name' => 'again', 'body' => '<p>again</p>', 'department_ids' => []]);
    ok('a second Accept is refused (one template, not two)', ($r['code'] ?? '') === 'already_decided', $r);

    echo "\n5. Decline\n";
    $r = $P('api/tickets/reply_template_suggestions.php', ['action' => 'suggest', 'template_id' => $mine, 'department_ids' => [], 'note' => '']);
    $s2 = (int)($r['id'] ?? 0);
    ok('the same template can be suggested again once decided', $s2 > 0, $r);
    $r = $A('api/tickets/reply_template_suggestions.php', ['action' => 'decline', 'id' => $s2, 'reason' => "$tag we have one"]);
    ok('decline works', ($r['success'] ?? false) && $conn->query("SELECT CONCAT(status, '|', decline_reason) FROM ticket_reply_template_suggestions WHERE id = $s2")->fetchColumn() === "declined|$tag we have one", $r);
    ok('the analyst gets a bell for that too', $bell($plain, 'reply_template.decided', $s2));
    $r = $A('api/tickets/reply_template_suggestions.php?view=decided');
    $ids = array_map(fn($s) => (int)$s['id'], $r['suggestions'] ?? []);
    ok('both show under Recently decided', in_array($s1, $ids, true) && in_array($s2, $ids, true));

    echo "\n6. Delete\n";
    $r = $A('api/tickets/delete_reply_template.php', ['id' => $newTpl]);
    ok('deleting a shared template removes its department links', ($r['success'] ?? false) && $links($newTpl) === [], $r);
} finally {
    foreach ($made['sessions'] as $f) @unlink($f);
    $in = fn(array $ids) => implode(',', array_map('intval', $ids ?: [0]));
    $conn->exec("DELETE FROM notifications WHERE event_type LIKE 'reply\\_template.%' AND (analyst_id IN (" . $in($made['analysts']) . ") OR entity_id IN (SELECT id FROM ticket_reply_template_suggestions WHERE analyst_id IN (" . $in($made['analysts']) . ")))");
    $conn->exec('DELETE FROM ticket_reply_template_suggestions WHERE analyst_id IN (' . $in($made['analysts']) . ')');
    $conn->exec('DELETE FROM ticket_reply_template_departments WHERE template_id IN (' . $in($made['templates']) . ') OR department_id IN (' . $in($made['depts']) . ')');
    $conn->exec('DELETE FROM ticket_reply_templates WHERE id IN (' . $in($made['templates']) . ')');
    $conn->exec('DELETE FROM tickets WHERE id IN (' . $in($made['tickets']) . ')');
    $conn->exec('DELETE FROM departments WHERE id IN (' . $in($made['depts']) . ')');
    $conn->exec('DELETE FROM analysts WHERE id IN (' . $in($made['analysts']) . ')');
    $left = (int)$conn->query("SELECT COUNT(*) FROM ticket_reply_templates WHERE name LIKE '$tag%'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM departments WHERE name LIKE '$tag%'")->fetchColumn();
    ok('nothing left behind', $left === 0, $left);
}

echo "\n" . str_repeat('=', 70) . "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
