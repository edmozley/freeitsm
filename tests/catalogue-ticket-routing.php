<?php
/* 🔴 NEVER OVER THE WEB. It writes analysts, a team, ticket types, a portal user, forms,
   requests and tickets, and removes them at the end. Run it against a disposable install. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Where an approved catalogue request's ticket goes (GH #348 slice 3) -
 * forms.catalogue_ticket_team_id / _analyst_id / _type_id, includes/catalogue_card.php.
 *
 * WHAT THIS PINS DOWN
 *   - approving raises the ticket in the item's team, with its analyst as assignee AND
 *     owner, and its ticket type
 *   - the control: an item with nothing set raises the ticket as before - nobody assigned
 *   - a new version of the form keeps the routing (or Save would delete it)
 *   - saving an inactive team or analyst, or an unknown type, is refused
 *   - an analyst made inactive AFTER it was saved is skipped when the ticket is raised,
 *     and the team still applies
 *   - a ticket type that belongs to a company other than the requester's is not used
 *   - the analyst's lifecycle footprint lists the item, with its own label
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/catalogue-ticket-routing.php   (from the prtest folder)
 * Everything is tagged zzcr and removed in the finally block.
 *
 * @wiki Catalogue-Shop-Design
 */

chdir(dirname(__DIR__));
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/services/forms.php';
require_once 'includes/catalogue_approvals.php';
require_once 'includes/analyst_lifecycle.php';

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
if ($db === '' || $db !== getenv('FREEITSM_TEST_DATABASE')) { echo "SKIPPED: set FREEITSM_TEST_DATABASE to the database this may write to (this one is $db).\n"; exit(0); }
if (!catalogueRoutingAvailable($conn)) { echo "SKIPPED: run Database Verification first.\n"; exit(0); }

$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok    $label\n"; } else { $fail++; echo "  FAIL  $label" . ($detail !== '' ? "  - $detail" : '') . "\n"; }
}
function refused(callable $fn): string { try { $fn(); return ''; } catch (Throwable $e) { return $e->getMessage(); } }

echo "Catalogue ticket routing (GH #348 slice 3)\n" . str_repeat('=', 64) . "\n";
$tag = 'zzcr' . bin2hex(random_bytes(3));
$made = ['analysts' => [], 'users' => [], 'forms' => [], 'teams' => [], 'types' => []];

try {
    $mkAnalyst = function (string $name, bool $admin = false) use ($conn, $tag, &$made) {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin) VALUES (?, 'x', ?, ?, 1, ?)")
             ->execute([$tag . $name, 'ZZCR ' . $name, $tag . $name . '@example.invalid', $admin ? 1 : 0]);
        return $made['analysts'][] = (int)$conn->lastInsertId();
    };
    $approver = $mkAnalyst('approver'); $assignee = $mkAnalyst('assignee'); $admin = $mkAnalyst('admin', true);
    $conn->prepare("INSERT INTO users (email, display_name, created_at) VALUES (?, 'ZZCR requester', UTC_TIMESTAMP())")->execute([$tag . 'req@example.invalid']);
    $user = $made['users'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO teams (name, is_active) VALUES (?, 1)")->execute(['ZZCR queue ' . $tag]);
    $team = $made['teams'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO teams (name, is_active) VALUES (?, 0)")->execute(['ZZCR gone ' . $tag]);
    $deadTeam = $made['teams'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO ticket_types (name, is_active, display_order, tenant_id) VALUES (?, 1, 99, NULL)")->execute(['ZZCR request ' . $tag]);
    $type = $made['types'][] = (int)$conn->lastInsertId();
    $otherTenant = (int)$conn->query("SELECT id FROM tenants ORDER BY id LIMIT 1")->fetchColumn();
    $conn->prepare("INSERT INTO ticket_types (name, is_active, display_order, tenant_id) VALUES (?, 1, 99, ?)")->execute(['ZZCR theirs ' . $tag, $otherTenant ?: null]);
    $theirType = $made['types'][] = (int)$conn->lastInsertId();

    $ctx = new ActorContext(actorId: $admin, source: 'ui');
    $_SESSION = ['analyst_id' => $admin];
    $mkForm = function (array $extra) use ($conn, $ctx, &$made) {
        $id = (int)FormsService::saveForm($conn, $ctx, ['title' => 'ZZCR item', 'is_portal_visible' => 1, 'requires_approval' => 1,
            'fields' => [['field_type' => 'text', 'label' => 'ZZCR what']]] + $extra)['id'];
        return $made['forms'][] = $id;
    };
    $fieldOf = fn(int $formId) => (int)$conn->query("SELECT id FROM form_fields WHERE form_id = $formId LIMIT 1")->fetchColumn();
    $submit  = fn(int $formId) => FormsService::submitForm($conn, new ActorContext(actorId: 0, source: 'portal'), $formId, [$fieldOf($formId) => 'ZZCR thing'], $user);
    $approve = function (int $sid) use ($conn, $approver) { $_SESSION = ['analyst_id' => $approver]; return catalogueApprovalDecide($conn, $approver, $sid, 'approved'); };
    $ticket  = fn(int $id) => $conn->query("SELECT assigned_team_id, assigned_analyst_id, owner_id, ticket_type_id FROM tickets WHERE id = $id")->fetch(PDO::FETCH_ASSOC);

    // ---- 1. The control: nothing set ----
    $plain = $mkForm(['approver_id' => $approver]);
    $r = $approve($submit($plain));
    $t = $ticket((int)$r['ticket_id']);
    check('control: an item with no routing raises the ticket with nobody assigned', $t && $t['assigned_team_id'] === null && $t['assigned_analyst_id'] === null);

    // ---- 2. Routed ----
    $_SESSION = ['analyst_id' => $admin];
    $routed = $mkForm(['approver_id' => $approver, 'catalogue_ticket_team_id' => $team,
                       'catalogue_ticket_analyst_id' => $assignee, 'catalogue_ticket_type_id' => $type]);
    $r = $approve($submit($routed));
    $t = $ticket((int)$r['ticket_id']);
    check('approved: the ticket is in the item\'s team', (int)($t['assigned_team_id'] ?? 0) === $team, json_encode($t));
    check('...assigned to its analyst, who is also the owner', (int)($t['assigned_analyst_id'] ?? 0) === $assignee && (int)($t['owner_id'] ?? 0) === $assignee);
    check('...with its ticket type', (int)($t['ticket_type_id'] ?? 0) === $type);

    // ---- 3. A new version keeps it ----
    $_SESSION = ['analyst_id' => $admin];
    $src = $conn->query("SELECT * FROM forms WHERE id = $routed")->fetch(PDO::FETCH_ASSOC);
    $v = FormsService::createVersion($conn, $ctx, $routed);
    $newId = (int)($v['id'] ?? $v['new_id'] ?? $v['form_id'] ?? 0);
    if ($newId) $made['forms'][] = $newId;
    $nv = $newId ? $conn->query("SELECT catalogue_ticket_team_id, catalogue_ticket_analyst_id, catalogue_ticket_type_id FROM forms WHERE id = $newId")->fetch(PDO::FETCH_ASSOC) : null;
    check('a new version of the form keeps the routing', $nv && (int)$nv['catalogue_ticket_team_id'] === $team
        && (int)$nv['catalogue_ticket_analyst_id'] === $assignee && (int)$nv['catalogue_ticket_type_id'] === $type, json_encode([$v, $nv]));

    // ---- 4. Refused on save ----
    check('saving an inactive team is refused', str_contains(refused(fn() => FormsService::saveForm($conn, $ctx, ['id' => $plain, 'catalogue_ticket_team_id' => $deadTeam])), 'not active'));
    check('saving an unknown ticket type is refused', str_contains(refused(fn() => FormsService::saveForm($conn, $ctx, ['id' => $plain, 'catalogue_ticket_type_id' => 2147480000])), 'not active'));

    // ---- 5. Stale analyst skipped at raise time ----
    $conn->prepare("UPDATE analysts SET is_active = 0 WHERE id = ?")->execute([$assignee]);
    $r = $approve($submit($routed));
    $t = $ticket((int)$r['ticket_id']);
    check('an analyst deactivated since is skipped - the ticket is still raised', $t && $t['assigned_analyst_id'] === null);
    check('...and the team still applies', (int)($t['assigned_team_id'] ?? 0) === $team);
    $conn->prepare("UPDATE analysts SET is_active = 1 WHERE id = ?")->execute([$assignee]);

    // ---- 6. Another company's ticket type ----
    $_SESSION = ['analyst_id' => $admin];
    $theirs = $mkForm(['approver_id' => $approver, 'catalogue_ticket_type_id' => $theirType]);
    $r = $approve($submit($theirs));
    $t = $ticket((int)$r['ticket_id']);
    check('a ticket type of another company is not used for this requester', (int)($t['ticket_type_id'] ?? 0) !== $theirType, json_encode($t));

    // ---- 7. The analyst lifecycle ----
    $fp = analystFootprint($conn, $assignee);
    check('the analyst\'s footprint lists the item with its own label', isset($fp['setup']['Catalogue items whose tickets are assigned to them']), json_encode($fp['setup'] ?? null));
} finally {
    foreach ($made['forms'] as $fid) {
        foreach ($conn->query("SELECT ticket_id FROM form_submissions WHERE form_id = " . (int)$fid . " AND ticket_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $tid) {
            foreach (['emails', 'ticket_audit', 'ticket_type_auto_log'] as $tb) { try { $conn->prepare("DELETE FROM $tb WHERE ticket_id = ?")->execute([$tid]); } catch (Throwable $e) {} }
            $conn->prepare("UPDATE form_submissions SET ticket_id = NULL WHERE ticket_id = ?")->execute([$tid]);
            try { $conn->prepare("DELETE FROM tickets WHERE id = ?")->execute([$tid]); } catch (Throwable $e) { echo "  (ticket $tid left: " . $e->getMessage() . ")\n"; }
        }
        foreach (['form_submission_data sd JOIN form_submissions s ON s.id = sd.submission_id' => 'DELETE sd FROM form_submission_data sd JOIN form_submissions s ON s.id = sd.submission_id WHERE s.form_id = ?',
                  'events' => 'DELETE e FROM form_approval_events e JOIN form_submissions s ON s.id = e.submission_id WHERE s.form_id = ?'] as $sql) {
            try { $conn->prepare($sql)->execute([$fid]); } catch (Throwable $e) {}
        }
        try { $conn->prepare("DELETE FROM form_submissions WHERE form_id = ?")->execute([$fid]); } catch (Throwable $e) {}
    }
    foreach (array_reverse($made['forms']) as $fid) {
        $conn->prepare("DELETE FROM form_fields WHERE form_id = ?")->execute([$fid]);
        try { $conn->prepare("UPDATE forms SET parent_form_id = NULL WHERE parent_form_id = ?")->execute([$fid]); $conn->prepare("DELETE FROM forms WHERE id = ?")->execute([$fid]); } catch (Throwable $e) {}
    }
    foreach ($made['types'] as $id) { try { $conn->prepare("DELETE FROM ticket_types WHERE id = ?")->execute([$id]); } catch (Throwable $e) {} }
    foreach ($made['teams'] as $id) { try { $conn->prepare("DELETE FROM teams WHERE id = ?")->execute([$id]); } catch (Throwable $e) {} }
    foreach ($made['users'] as $id) { try { $conn->prepare("DELETE FROM users WHERE id = ?")->execute([$id]); } catch (Throwable $e) {} }
    foreach ($made['analysts'] as $id) { try { $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$id]); } catch (Throwable $e) {} }
    $left = (int)$conn->query("SELECT COUNT(*) FROM forms WHERE title = 'ZZCR item'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM analysts WHERE username LIKE '$tag%'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM teams WHERE name LIKE 'ZZCR %$tag'")->fetchColumn();
    check('cleanup removed everything it made', $left === 0, "$left left");
    echo str_repeat('-', 64) . "\n$pass passed, $fail failed\n";
    exit($fail ? 1 : 0);
}
