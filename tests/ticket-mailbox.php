<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #677: which mailbox an analyst reply uses.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> php tests/ticket-mailbox.php
 *
 * The public seam is getMailboxForTicket() in api/tickets/send_email.php. The
 * endpoint cannot be required (it starts a session and handles a request), so
 * the function is lifted with the same token pattern used by the existing email
 * tests. Fixtures run in one transaction which is always rolled back; no email
 * is sent.
 */

$root = dirname(__DIR__);
require_once "$root/config.php";
require_once "$root/includes/functions.php";
require_once "$root/includes/tenancy.php";
require_once "$root/includes/encryption.php";
$helper = "$root/includes/ticket_mailbox.php";
if (is_file($helper)) require_once $helper;

$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected) { echo "Set FREEITSM_TEST_DATABASE to the throwaway database.\n"; exit(1); }
$conn = connectToDatabase();
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    echo "Refusing to run outside the throwaway database.\n";
    exit(1);
}

$pass = 0; $fail = 0;
function check677(string $label, bool $condition, string $detail = ''): void {
    global $pass, $fail;
    if ($condition) { $pass++; echo "  PASS  $label\n"; }
    else { $fail++; echo "  FAIL  $label" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}

// Lift the public endpoint function without executing the endpoint itself.
$tokens = token_get_all(file_get_contents("$root/api/tickets/send_email.php"));
$source = ''; $depth = 0; $on = false;
foreach ($tokens as $k => $token) {
    $text = is_array($token) ? $token[1] : $token;
    if (!$on && is_array($token) && $token[0] === T_FUNCTION) {
        for ($j = $k + 1; is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE; $j++);
        if (is_array($tokens[$j]) && $tokens[$j][1] === 'getMailboxForTicket') $on = true;
    }
    if (!$on) continue;
    $source .= $text;
    if ($text === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) $depth++;
    if ($text === '}') { $depth--; if ($depth === 0) break; }
}
if ($source === '') throw new RuntimeException('getMailboxForTicket() was not found.');
eval($source);

$tag = 'zz677' . bin2hex(random_bytes(3));
$default = getDefaultTenantId($conn);
$conn->beginTransaction();
try {
    $newTenant = function (string $name) use ($conn, $tag): int {
        $conn->prepare("INSERT INTO tenants (name, is_default, is_active) VALUES (?, 0, 1)")
            ->execute(["$tag $name"]);
        return (int)$conn->lastInsertId();
    };
    $newMailbox = function (string $name, ?int $tenantId, int $active = 1, string $provider = 'imap', ?string $token = null) use ($conn, $tag): int {
        $conn->prepare("INSERT INTO target_mailboxes
            (name, provider, azure_tenant_id, azure_client_id, azure_client_secret, oauth_redirect_uri,
             imap_server, imap_port, target_mailbox, is_active, tenant_id, token_data)
            VALUES (?, ?, '', '', '', '', '127.0.0.1', 993, ?, ?, ?, ?)")
            ->execute(["$tag $name", $provider, "$name@$tag.invalid", $active, $tenantId, $token]);
        return (int)$conn->lastInsertId();
    };
    $newTicket = function (?int $tenantId, string $subject) use ($conn, $tag): int {
        $conn->prepare("INSERT INTO tickets (tenant_id, ticket_number, subject) VALUES (?, ?, ?)")
            ->execute([$tenantId, "$tag-" . bin2hex(random_bytes(3)), "$tag $subject"]);
        return (int)$conn->lastInsertId();
    };
    $newEmail = function (int $ticketId, ?int $mailboxId, int $initial, string $direction, string $subject) use ($conn, $tag): int {
        $conn->prepare("INSERT INTO emails
            (ticket_id, subject, received_datetime, is_initial, direction, mailbox_id)
            VALUES (?, ?, UTC_TIMESTAMP(), ?, ?, ?)")
            ->execute([$ticketId, "$tag $subject", $initial, $direction, $mailboxId]);
        return (int)$conn->lastInsertId();
    };

    // Create every company before the first tenancy count is cached.
    $companyB = $newTenant('company B');
    $companyC = $newTenant('company C');
    $companyD = $newTenant('company D');
    check677('fixture is multi-company', isMultiTenant($conn));

    $mailboxA = $newMailbox('company A pinned', $default);
    $mailboxA2 = $newMailbox('company A second', $default);
    $mailboxB = $newMailbox('aaa other company', $companyB);
    $inactiveA = $newMailbox('aaa inactive', $default, 0);
    $tokenlessA = $newMailbox('aaa tokenless', $default, 1, 'microsoft');
    $shared = $newMailbox('shared intake', null);

    $ticketWithoutMailbox = $newTicket($default, 'no mailbox');
    $resolved = getMailboxForTicket($conn, $ticketWithoutMailbox);
    check677('a ticket with no mailbox falls back to its company sendable mailbox',
        is_array($resolved) && (int)($resolved['id'] ?? 0) === $mailboxA,
        is_array($resolved) ? json_encode(['id' => $resolved['id'] ?? null]) : gettype($resolved));

    $ticketNullInitial = $newTicket($default, 'null initial mailbox');
    $newEmail($ticketNullInitial, null, 1, 'Inbound', 'null initial');
    $nullInitial = getMailboxForTicket($conn, $ticketNullInitial);
    check677('a NULL initial mailbox also uses the authorized fallback',
        is_array($nullInitial) && (int)($nullInitial['id'] ?? 0) === $mailboxA);

    $ticketShared = $newTicket($companyC, 'shared only');
    $sharedResolved = getMailboxForTicket($conn, $ticketShared);
    check677('a company with no pinned mailbox uses shared intake',
        is_array($sharedResolved) && (int)($sharedResolved['id'] ?? 0) === $shared);

    $ticketDefault = $newTicket(null, 'default owned');
    $defaultResolved = getMailboxForTicket($conn, $ticketDefault);
    check677('a NULL ticket tenant follows the Default company convention',
        is_array($defaultResolved) && (int)($defaultResolved['id'] ?? 0) === $mailboxA);

    $ticketWithOriginal = $newTicket($default, 'original mailbox');
    $newEmail($ticketWithOriginal, $mailboxB, 1, 'Inbound', 'original');
    $original = getMailboxForTicket($conn, $ticketWithOriginal, $mailboxA2);
    check677('an existing original mailbox is preserved even when another id is posted',
        is_array($original) && (int)($original['id'] ?? 0) === $mailboxB,
        is_array($original) ? json_encode(['id' => $original['id'] ?? null]) : gettype($original));
    $originalInvalid = getMailboxForTicket($conn, $ticketWithOriginal, $inactiveA);
    check677('an original mailbox ignores even an unauthorized posted id',
        is_array($originalInvalid) && (int)($originalInvalid['id'] ?? 0) === $mailboxB,
        is_array($originalInvalid) ? json_encode(['id' => $originalInvalid['id'] ?? null]) : gettype($originalInvalid));

    $chosen = getMailboxForTicket($conn, $ticketWithoutMailbox, $mailboxA2);
    check677('an authorized From choice is honored when no original exists',
        is_array($chosen) && (int)($chosen['id'] ?? 0) === $mailboxA2,
        is_array($chosen) ? json_encode(['id' => $chosen['id'] ?? null]) : gettype($chosen));

    foreach (['other company' => $mailboxB, 'inactive' => $inactiveA, 'tokenless' => $tokenlessA] as $label => $invalidId) {
        $error = '';
        try { getMailboxForTicket($conn, $ticketWithoutMailbox, $invalidId); }
        catch (Throwable $e) { $error = $e instanceof ServiceError ? $e->errorCode : get_class($e); }
        check677("a $label From choice is refused", $error === 'invalid_field', $error);
    }

    $ticketSticky = $newTicket($default, 'subsequent reply');
    $newEmail($ticketSticky, $mailboxA, 0, 'Outbound', 'first fallback');
    $newEmail($ticketSticky, $mailboxA2, 0, 'Outbound', 'later choice');
    $conn->prepare("UPDATE emails SET received_datetime = '2027-01-01 00:00:00' WHERE ticket_id = ?")
        ->execute([$ticketSticky]);   // force the timestamp tie; e.id must break it deterministically
    $sticky = getMailboxForTicket($conn, $ticketSticky, $mailboxA2);
    check677('subsequent replies retain the first stored sender when timestamps tie',
        is_array($sticky) && (int)($sticky['id'] ?? 0) === $mailboxA);

    $singleRows = ticketSendableMailboxRows($conn, null, false);
    $singleIds = array_map(fn($row) => (int)$row['id'], $singleRows);
    check677('the single-company list ignores tenant pins but still refuses inactive/tokenless rows',
        in_array($mailboxA, $singleIds, true) && in_array($mailboxA2, $singleIds, true)
        && in_array($mailboxB, $singleIds, true) && in_array($shared, $singleIds, true)
        && !in_array($inactiveA, $singleIds, true) && !in_array($tokenlessA, $singleIds, true));
    check677('the single-company list keeps deterministic name ordering', ($singleIds[0] ?? 0) === $mailboxB);

    $ticketNoAuthorized = $newTicket($companyD, 'no authorized mailbox');
    $conn->prepare("UPDATE target_mailboxes SET is_active = 0 WHERE id = ?")->execute([$shared]);
    $none = getMailboxForTicket($conn, $ticketNoAuthorized);
    check677('no authorized mailbox returns null for the endpoint to refuse', $none === null, gettype($none));
} finally {
    if ($conn->inTransaction()) $conn->rollBack();
}

$left = 0;
foreach (['tenants' => 'name', 'target_mailboxes' => 'name', 'tickets' => 'subject', 'emails' => 'subject'] as $table => $column) {
    $stmt = $conn->prepare("SELECT COUNT(*) FROM `$table` WHERE `$column` LIKE ?");
    $stmt->execute(["$tag%"]);
    $left += (int)$stmt->fetchColumn();
}
check677('nothing survived (rolled back)', $left === 0, "$left rows");

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
