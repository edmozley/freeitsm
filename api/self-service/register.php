<?php
/**
 * API: Self-Service Portal Registration
 * POST {email, display_name} - emails a confirmation link to the address.
 *
 * TRAP: registration carries NO password. Whoever opens the link chooses it there
 * (self-service/verify-email.php). It used to park the registrant's password in the
 * link and apply it when the link was opened, so registering SOMEONE ELSE'S address
 * gave their account the registrant's password the moment its owner - or their mail
 * scanner - opened the link.
 *
 * TRAP: the answer is the same whatever accounts exist (an analyst, a portal account
 * with a password, a directory account, a leaver): "check your inbox". A different
 * message for each told anyone which addresses have which kind of account. Only a
 * refusal by the address's domain says so - that reveals a setting, not an account.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
$email = strtolower(trim($input['email'] ?? ''));
$displayName = trim($input['display_name'] ?? '');

// Validate fields (no password: it is chosen on the confirmation page)
if (empty($email) || empty($displayName)) {
    echo json_encode(['success' => false, 'error' => 'All fields are required']);
    exit;
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(['success' => false, 'error' => 'Please enter a valid email address']);
    exit;
}

try {
    $conn = connectToDatabase();

    // Self-registration is off unless an admin enabled it (System → Security).
    require_once '../../includes/self_service.php';
    if (!selfServiceRegistrationEnabled($conn)) {
        echo json_encode(['success' => false, 'error' => 'Self-service registration is not enabled. Please contact your service desk.']);
        exit;
    }

    // 5.12.0: limits on asking - per IP and per address (includes/portal_registration.php).
    require_once '../../includes/portal_registration.php';
    if (($wait = portalRegistrationThrottle($conn, 'register', $email)) > 0) {
        http_response_code(429);
        echo json_encode(['success' => false, 'error' => 'Too many attempts. Please try again in ' . $wait . ' minute' . ($wait === 1 ? '' : 's') . '.']);
        exit;
    }

    // The same reply whatever the address turns out to be (see the header).
    $sameAnswer = function () {
        echo json_encode(['success' => true, 'pending' => true,
                          'message' => 'Almost there - check your inbox. If this address can have an account, we\'ve emailed it a link to choose your password.']);
        exit;
    };

    // Check if email belongs to an analyst account
    $analystStmt = $conn->prepare("SELECT id FROM analysts WHERE email = ?");
    $analystStmt->execute([$email]);
    if ($analystStmt->fetch()) $sameAnswer();

    // If a real (password-set) account already exists, don't start a registration.
    $userStmt = $conn->prepare("SELECT id, password_hash, auth_provider_id FROM users WHERE email = ?");
    $userStmt->execute([$email]);
    $existingUser = $userStmt->fetch(PDO::FETCH_ASSOC);
    if ($existingUser && !empty($existingUser['password_hash'])) $sameAnswer();   // they sign in, or reset their password

    // An account that signs in through a directory or an identity provider has
    // NO local password by design, so it looks "unclaimed" to the check above.
    // Letting someone register against it would hand that account a second
    // credential the directory cannot revoke — and would strand the real owner
    // with a password that never works, because the login routes a pinned
    // account to its provider and never checks a local hash.
    // (An address-book contact is linked but signs in here - it may register
    // like any other passwordless account. See userSignsInElsewhere().)
    require_once '../../includes/users.php';
    if ($existingUser && userSignsInElsewhere($conn, $existingUser['auth_provider_id'] ?? 0)) $sameAnswer();

    // 5.12.0: may this address sign up at all? 'refuse' is decided HERE, before any
    // email goes out, so a refused address is never sent anything; it is written to
    // the record with who asked. 'pending' is decided when the link is opened
    // (verify-email.php) - a held sign-up still has to prove it owns the mailbox.
    // The message is the same whatever the reason, and says nothing about the domain list.
    [$verdict, $why] = portalRegistrationDecision($conn, $email, $existingUser ? portalRegistrationUserRow($conn, (int)$existingUser['id']) : null);
    if ($verdict === 'refuse') {
        portalRegistrationLog($conn, ['email' => $email, 'display_name' => $displayName, 'outcome' => 'refused', 'reason' => $why,
                                      'user_id' => $existingUser['id'] ?? null]);
        if ($why !== 'unapproved_domain') $sameAnswer();   // declined before, or left: says nothing about the account
        echo json_encode(['success' => false, 'error' => 'We can\'t create a portal account for this address. Please contact your service desk.']);
        exit;
    }

    // ------------------------------------------------------------------
    // Everything below covers BOTH a brand-new email and an existing
    // *passwordless* account (one auto-created from an inbound email, web
    // chat or a ticket). We do NOT set a password or sign anyone in here.
    // Instead we email a confirmation link to the address itself, and the
    // password is chosen on the page that link opens — so registering an email
    // you don't control can't take over someone else's account. No password is
    // parked: the person who opens the link chooses it there.
    // ------------------------------------------------------------------
    require_once '../../includes/self_service_email.php';

    $rawToken  = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $rawToken);

    // One live token per email — a fresh registration supersedes any pending one.
    $conn->prepare("DELETE FROM user_verification_tokens WHERE email = ?")->execute([$email]);
    $conn->prepare(
        "INSERT INTO user_verification_tokens (email, password_hash, display_name, token_hash, expires_at, created_at)
         VALUES (?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 24 HOUR), UTC_TIMESTAMP())"
    )->execute([$email, '', $displayName, $tokenHash]);   // password_hash stays '' (the column is NOT NULL)

    $link = ssBuildVerifyUrl($conn, $rawToken, $email);   // '' = no trusted address (logged)
    $sent = $link !== '' && ssSendSystemEmail(
        $conn, $email,
        'Confirm your account',
        ssVerifyEmailBody($displayName, $link)
    );

    if (!$sent) {
        // Fail closed: no email means no verification means no account. Bin the
        // token so nothing is left half-created, and tell them plainly.
        $conn->prepare("DELETE FROM user_verification_tokens WHERE token_hash = ?")->execute([$tokenHash]);
        echo json_encode(['success' => false, 'error' => 'We couldn\'t send a confirmation email right now. Please contact your service desk.']);
        exit;
    }

    echo json_encode([
        'success' => true,
        'pending' => true,
        'message' => 'Almost there - check your inbox. If this address can have an account, we\'ve emailed it a link to choose your password.'
    ]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => 'Registration failed. Please try again.']);
}
