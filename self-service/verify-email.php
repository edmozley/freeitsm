<?php
/**
 * Self-service email verification landing page.
 *
 * Opened from the confirmation link in a registration email. Validates the
 * token and asks whoever opened it to CHOOSE their password; that POST sets it
 * (creating the users row if this was a brand-new email), signs them in, and
 * sends them to the portal. This is the ONLY place a self-service password gets
 * set from registration.
 *
 * TRAP: opening the link (GET) never sets a password or signs anyone in - mail
 * scanners and link previews open links too; only the POST of the form does. And the password is never one the registrant typed: that was
 * parked in the link and applied here, so registering someone else's address
 * gave their account the registrant's password when its owner opened the link.
 *
 * 5.12.0: unless the address is from a domain nobody approved - then the account is
 * made (the mailbox is now proven) but HELD for an administrator, and nobody is
 * signed in. Refused addresses never get here: register.php sends them nothing.
 * See includes/portal_registration.php.
 */
session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/tenancy.php';
require_once __DIR__ . '/../includes/users.php';   // userSignsInElsewhere()
require_once __DIR__ . '/../includes/portal_registration.php';   // who may sign up (5.12.0)

$ok = false;
$heading = 'Link invalid or expired';
$message = 'This confirmation link is no longer valid. Please register again to get a fresh one.';

$token = (string)($_POST['token'] ?? ($_GET['token'] ?? ''));
$showForm = false;      // the "choose your password" form
$formError = '';
$formEmail = '';
if ($token !== '' && preg_match('/^[0-9a-f]{64}$/i', $token)) {
    try {
        $conn = connectToDatabase();
        $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $tokenHash = hash('sha256', $token);

        $stmt = $conn->prepare(
            "SELECT id, email, password_hash, display_name
             FROM user_verification_tokens
             WHERE token_hash = ? AND expires_at > UTC_TIMESTAMP()"
        );
        $stmt->execute([$tokenHash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row) {
            $email = strtolower(trim($row['email']));

            // Guard against a race: if a real (password-set) account appeared in
            // the meantime, don't overwrite it.
            $u = $conn->prepare("SELECT id, password_hash, auth_provider_id FROM users WHERE email = ?");
            $u->execute([$email]);
            $existing = $u->fetch(PDO::FETCH_ASSOC);

            if ($existing && !empty($existing['password_hash'])) {
                $heading = 'Already confirmed';
                $message = 'This account is already set up. Please sign in.';
            } elseif (!$existing && (function () use ($conn, $email) {
                require_once __DIR__ . '/../includes/user_emails.php';
                $o = userEmailOwner($conn, $email);
                return $o && $o['kind'] === 'linked';
            })()) {
                // GH #308: the address is linked to an existing account, as one of its OTHER
                // addresses - it cannot become a second account of its own (one owner per
                // address). Only the mailbox's owner reaches this page, so saying so reveals
                // nothing to anyone else. Linked addresses never sign in (mail only).
                $conn->prepare("DELETE FROM user_verification_tokens WHERE email = ?")->execute([$email]);
                $heading = 'Use your main account';
                $message = 'This address is already linked to an account here as one of its other addresses. Please sign in with that account\'s main address.';
            } elseif ($existing && userSignsInElsewhere($conn, $existing['auth_provider_id'] ?? 0)) {
                // The same guard register.php applies, repeated here because the
                // token may have been issued BEFORE the account was linked to a
                // directory — a token minted yesterday must not be able to plant
                // a local password on an account that is now directory-backed.
                $heading = 'Use your work account';
                $message = 'This account now signs in with your work details. Please use those on the sign-in page.';
            } elseif (($verdict = portalRegistrationDecision($conn, $email, $existing ? portalRegistrationUserRow($conn, (int)$existing['id']) : null))[0] === 'refuse') {
                // The setting changed to "refuse" (or an administrator declined them)
                // after the link went out. Nothing is made; the record says who tried.
                $conn->prepare("DELETE FROM user_verification_tokens WHERE email = ?")->execute([$email]);
                portalRegistrationLog($conn, ['email' => $email, 'display_name' => $row['display_name'], 'outcome' => 'refused',
                                              'reason' => $verdict[1], 'user_id' => $existing['id'] ?? null]);
                $heading = 'Account not created';
                $message = 'We can\'t create a portal account for this address. Please contact your service desk.';
            } else {
                // The password, chosen now by whoever opened the link (see the header).
                $posted = $_SERVER['REQUEST_METHOD'] === 'POST';
                $pw  = (string)($_POST['password'] ?? '');
                $pw2 = (string)($_POST['confirm_password'] ?? '');
                if ($posted) {
                    require_once __DIR__ . '/../includes/password_policy.php';
                    if ($pw === '')                                   $formError = 'Please choose a password.';
                    elseif ($why = passwordPolicyError($pw))           $formError = $why;
                    elseif (strlen($pw) < 8)                           $formError = 'Password must be at least 8 characters.';
                    elseif ($pw !== $pw2)                              $formError = 'Passwords do not match.';
                }
                if (!$posted || $formError !== '') {
                    $showForm  = true;
                    $formEmail = $email;
                } else {
                $newHash = password_hash($pw, PASSWORD_BCRYPT);
                // Work out their company from the confirmed address. On the claim
                // path we only FILL A BLANK - an admin who has already filed this
                // person by hand outranks anything we can infer from a domain.
                $newTenantId = resolveTenantForNewUser($conn, $email);

                if ($existing) {
                    $conn->prepare("UPDATE users SET password_hash = ?, display_name = COALESCE(NULLIF(?, ''), display_name) WHERE id = ?")
                         ->execute([$newHash, $row['display_name'], $existing['id']]);
                    $userId = (int)$existing['id'];
                    if ($newTenantId !== null) {
                        $conn->prepare("UPDATE users SET tenant_id = ? WHERE id = ? AND tenant_id IS NULL")
                             ->execute([$newTenantId, $userId]);
                    }
                } else {
                    $conn->prepare("INSERT INTO users (email, display_name, password_hash, tenant_id, created_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())")
                         ->execute([$email, $row['display_name'], $newHash, $newTenantId]);
                    $userId = (int)$conn->lastInsertId();
                }

                // Consume every pending token for this email.
                $conn->prepare("DELETE FROM user_verification_tokens WHERE email = ?")->execute([$email]);

                // 5.12.0: held for an administrator - the account exists, nobody is signed in.
                if ($verdict[0] === 'pending') {
                    $wasPending = $verdict[1] === 'still_pending';
                    $conn->prepare("UPDATE users SET portal_approval = 'pending' WHERE id = ?")->execute([$userId]);
                    portalRegistrationLog($conn, ['email' => $email, 'display_name' => $row['display_name'], 'outcome' => 'pending',
                                                  'reason' => $verdict[1], 'user_id' => $userId]);
                    if (!$wasPending) portalRegistrationTellAdmins($conn, $email);
                    $heading = 'Waiting for approval';
                    $message = 'Thanks - your address is confirmed. The service desk will check your account before you can sign in, and you can sign in as soon as they have.';
                    throw new PortalRegistrationHeld();
                }
                portalRegistrationLog($conn, ['email' => $email, 'display_name' => $row['display_name'], 'outcome' => 'approved',
                                              'reason' => $verdict[1], 'user_id' => $userId]);

                // Sign them in (same session shape as login/register).
                sessionPromoteToAuthenticated();   // rotate the session id — see includes/session_security.php
                $_SESSION['ss_user_id']    = $userId;
                $_SESSION['ss_user_email'] = $email;
                $_SESSION['ss_user_name']  = $row['display_name'] ?: $email;
                portalSessionMark($conn, $userId);   // which password this session signed in with (portal_active_gate.php)

                header('Location: index.php');
                exit;
                }   // the password was chosen
            }
        }
    } catch (PortalRegistrationHeld $e) {
        // Not an error: $heading and $message say "waiting for approval".
    } catch (Exception $e) {
        error_log('verify-email error: ' . $e->getMessage());
        $message = 'Something went wrong confirming your account. Please try registering again.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Confirm your account - FreeITSM</title>
    <style>
        body { font-family: 'Segoe UI', Arial, sans-serif; background: #f0ede8; color: #2c3e50;
               display: flex; align-items: center; justify-content: center; min-height: 100vh; margin: 0; }
        .card { background: #fff; border-radius: 14px; box-shadow: 0 8px 30px rgba(0,0,0,.1);
                max-width: 440px; width: 90%; padding: 40px 34px; text-align: center; }
        h1 { font-size: 1.4rem; margin: 0 0 10px; color: #1b4332; }
        p { color: #5a6c7d; line-height: 1.6; margin: 0 0 22px; }
        form { text-align: left; }
        label { display: block; font-weight: 600; margin: 12px 0 4px; }
        input[type=password] { width: 100%; box-sizing: border-box; padding: 10px; border: 1px solid #cfd8dc; border-radius: 8px; font-size: 16px; }
        form .btn { margin-top: 18px; border: 0; cursor: pointer; width: 100%; font-size: 16px; font-family: inherit; }
        .err { color: #b91c1c; }
        a.btn, .btn { display: inline-block; background: #2d6a4f; color: #fff; text-decoration: none;
                padding: 11px 24px; border-radius: 8px; font-weight: 600; }
    </style>
</head>
<body>
    <div class="card">
<?php if ($showForm): ?>
        <h1>Choose your password</h1>
        <p>For <?php echo htmlspecialchars($formEmail); ?></p>
        <?php if ($formError !== ''): ?><p class="err"><?php echo htmlspecialchars($formError); ?></p><?php endif; ?>
        <form method="post" action="verify-email.php" autocomplete="off">
            <input type="hidden" name="token" value="<?php echo htmlspecialchars($token); ?>">
            <input type="hidden" name="_csrf_token" value="<?php echo htmlspecialchars(csrfToken()); ?>">
            <label for="vePassword">Password</label>
            <input type="password" id="vePassword" name="password" required minlength="8" autocomplete="new-password">
            <label for="veConfirm">Confirm password</label>
            <input type="password" id="veConfirm" name="confirm_password" required minlength="8" autocomplete="new-password">
            <button type="submit" class="btn">Save</button>
        </form>
<?php else: ?>
        <h1><?php echo htmlspecialchars($heading); ?></h1>
        <p><?php echo htmlspecialchars($message); ?></p>
        <a class="btn" href="login.php">Go to sign in</a>
<?php endif; ?>
    </div>
</body>
</html>
