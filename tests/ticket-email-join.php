<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Who may add to a ticket by quoting its number (includes/ticket_email_join.php).
 *
 * The ticket's requester (main or linked address), an analyst, someone already on its
 * email thread and a requester of its company may; a stranger, a person of another
 * company and a requester marked as left may not - their email starts a new ticket.
 *
 * The control: every refused sender is one the old importer let in (it checked only
 * that the number existed), and every allowed one must still be let in.
 *
 * Uses an existing ticket READ-ONLY; makes ZZ people, a ZZ company and one ZZ email
 * row on that ticket, all removed in finally.
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/ticket-email-join.php   (from the prtest folder)
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/ticket_email_join.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
if ($db === '' || $db !== getenv('FREEITSM_TEST_DATABASE')) { echo "SKIPPED: set FREEITSM_TEST_DATABASE (this one is $db).\n"; exit(0); }

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void { global $pass, $fail; if ($ok) { $pass++; echo "  [PASS] $what\n"; } else { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? " - $detail" : '') . "\n"; } }

$tag = 'zztej' . bin2hex(random_bytes(3));
$made = ['users' => [], 'analysts' => [], 'emails' => [], 'tenants' => [], 'linked' => []];
try {
    $t = $conn->query("SELECT t.id, t.user_id, t.tenant_id FROM tickets t JOIN users u ON u.id = t.user_id
                        WHERE t.merged_into_id IS NULL AND t.tenant_id IS NOT NULL AND u.email LIKE '%@%' ORDER BY t.id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!$t) throw new RuntimeException('Needs a ticket with a requester and a company.');
    $ticket = (int)$t['id'];
    $reqEmail = (string)$conn->query("SELECT email FROM users WHERE id = " . (int)$t['user_id'])->fetchColumn();
    $person = function (string $n, ?int $tenant, int $active = 1) use ($conn, $tag, &$made): string {
        $conn->prepare("INSERT INTO users (email, display_name, tenant_id, is_active) VALUES (?, ?, ?, ?)")->execute(["$tag.$n@example.invalid", "ZZ $n", $tenant, $active]);
        $made['users'][] = (int)$conn->lastInsertId();
        return "$tag.$n@example.invalid";
    };
    $conn->prepare("INSERT INTO tenants (name) VALUES (?)")->execute(["$tag other"]);
    $other = $made['tenants'][] = (int)$conn->lastInsertId();

    echo "\nMay join\n";
    check('the requester', emailSenderMayJoinTicket($conn, $ticket, $reqEmail));
    check('...in any letter case', emailSenderMayJoinTicket($conn, $ticket, strtoupper($reqEmail)));
    if ($conn->query("SHOW TABLES LIKE 'user_email_addresses'")->fetchColumn()) {
        $conn->prepare("INSERT INTO user_email_addresses (user_id, email, added_via) VALUES (?, ?, 'analyst')")->execute([(int)$t['user_id'], "$tag.alias@example.invalid"]);
        $made['linked'][] = (int)$conn->lastInsertId();
        check('the requester, from one of their linked addresses', emailSenderMayJoinTicket($conn, $ticket, "$tag.alias@example.invalid"));
    }
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active) VALUES (?, 'x', 'ZZ', ?, 1)")->execute([$tag, "$tag.analyst@example.invalid"]);
    $made['analysts'][] = (int)$conn->lastInsertId();
    check('an analyst', emailSenderMayJoinTicket($conn, $ticket, "$tag.analyst@example.invalid"));
    $conn->prepare("INSERT INTO emails (exchange_message_id, subject, from_address, to_recipients, cc_recipients, ticket_id, is_initial, direction, processed_datetime)
                    VALUES (?, 'ZZ', ?, ?, ?, ?, 0, 'Outbound', UTC_TIMESTAMP())")
         ->execute(["$tag-1", 'desk@example.invalid', $reqEmail, "ZZ Supplier <$tag.supplier@example.invalid>; $tag.colleague@example.invalid", $ticket]);
    $made['emails'][] = (int)$conn->lastInsertId();
    check('someone copied in on the ticket\'s email ("Name <address>")', emailSenderMayJoinTicket($conn, $ticket, "$tag.supplier@example.invalid"));
    check('...or a bare address in a list', emailSenderMayJoinTicket($conn, $ticket, "$tag.colleague@example.invalid"));
    check('a requester of the ticket\'s company', emailSenderMayJoinTicket($conn, $ticket, $person('mate', (int)$t['tenant_id'])));

    echo "\nMay not (the old importer let every one of these in)\n";
    check('a stranger', !emailSenderMayJoinTicket($conn, $ticket, "$tag.stranger@example.invalid"));
    check('an address that merely CONTAINS one on the thread', !emailSenderMayJoinTicket($conn, $ticket, "x$tag.supplier@example.invalid"));
    check('a requester of another company', !emailSenderMayJoinTicket($conn, $ticket, $person('far', $other)));
    check('a requester of the company who has left', !emailSenderMayJoinTicket($conn, $ticket, $person('left', (int)$t['tenant_id'], 0)));
    check('a requester with no company', !emailSenderMayJoinTicket($conn, $ticket, $person('none', null)));
    check('no address at all', !emailSenderMayJoinTicket($conn, $ticket, ''));

    echo "\nWired into the importer\n";
    $src = (string)file_get_contents('api/tickets/check_mailbox_email.php');
    $at = strpos($src, 'emailSenderMayJoinTicket(');
    check('the importer asks, after both the number and the conversation have been matched',
          $at !== false && $at > strpos($src, '$ticketId = emailThreadTicket(') && $at < strpos($src, '$isInitial = 0;'));
} catch (Throwable $e) {
    check('the checks ran: ' . $e->getMessage(), false);
} finally {
    foreach ($made['emails'] as $id) $conn->prepare("DELETE FROM emails WHERE id = ?")->execute([$id]);
    foreach ($made['linked'] as $id) $conn->prepare("DELETE FROM user_email_addresses WHERE id = ?")->execute([$id]);
    foreach ($made['users'] as $id) $conn->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
    foreach ($made['analysts'] as $id) $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$id]);
    foreach ($made['tenants'] as $id) $conn->prepare("DELETE FROM tenants WHERE id = ?")->execute([$id]);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
