<?php
/**
 * Reset Password page
 * Validates a reset token from the URL and allows the user to set a new password.
 */
session_start();

// BASE_URL: this page is reachable as /reset-password and as /auth/reset-password.php,
// so every link it emits has to be absolute. config.php is what defines it (#74).
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/i18n_guarded.php';
i18nGuardedInit('auth');

// Already logged in
if (isset($_SESSION['analyst_id'])) {
    header('Location: ' . (defined('BASE_URL') ? BASE_URL : '/') . 'index.php');
    exit;
}

$token = $_GET['token'] ?? '';
?>
<!DOCTYPE html>
<html lang="<?= trLocale() ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle(null, tr('reset_title', 'Reset Password'))); ?></title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }

        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
        }

        .container {
            background: var(--surface, #fff);
            padding: 40px;
            border-radius: var(--radius-xl, 10px);
            box-shadow: var(--shadow-3, 0 10px 40px rgba(0, 0, 0, 0.2));
            /* Full width less a margin each side, so on a phone the card never
               touches the screen edges. */
            width: calc(100% - 2 * var(--space-5, 20px));
            max-width: 400px;
        }
        /* On a phone the 40px padding leaves the fields a narrow column. */
        @media (max-width: 480px) {
            .container { padding: var(--space-6, 24px) var(--space-5, 20px); }
        }

        .header {
            text-align: center;
            margin-bottom: var(--space-6, 24px);
        }

        .header .icon {
            width: 48px;
            height: 48px;
            color: #667eea;
            margin-bottom: var(--space-4, 16px);
        }

        .header h1 {
            color: #333;
            font-size: var(--font-size-4xl, 24px);
            margin-bottom: var(--space-2, 8px);
        }

        .header p {
            color: #666;
            font-size: var(--font-size-lg, 14px);
            line-height: 1.5;
        }

        .form-group {
            margin-bottom: 18px;
        }

        .form-group label {
            display: block;
            margin-bottom: 6px;
            color: #333;
            font-weight: 500;
            font-size: var(--font-size-md, 13px);
        }

        .form-group input {
            width: 100%;
            padding: var(--space-3, 12px);
            border: 1px solid #ddd;
            border-radius: 5px;
            font-size: var(--font-size-lg, 14px);
            transition: border-color 0.3s;
        }

        .form-group input:focus {
            outline: none;
            border-color: #667eea;
        }

        .msg {
            padding: 10px 14px;
            border-radius: 5px;
            margin-bottom: var(--space-4, 16px);
            font-size: var(--font-size-md, 13px);
            display: none;
            line-height: 1.5;
        }

        .msg.error {
            display: block;
            background: #fee;
            color: #c33;
            border-left: 4px solid #c33;
        }

        .msg.success {
            display: block;
            background: #e8f5e9;
            color: #2e7d32;
            border-left: 4px solid #2e7d32;
        }

        .submit-btn {
            width: 100%;
            padding: var(--space-3, 12px);
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border: none;
            border-radius: 5px;
            font-size: var(--font-size-xl, 16px);
            font-weight: 600;
            cursor: pointer;
            transition: transform 0.2s;
        }

        .submit-btn:hover { transform: translateY(-2px); }
        .submit-btn:active { transform: translateY(0); }
        .submit-btn:disabled { opacity: 0.6; cursor: not-allowed; transform: none; }

        .back-link {
            display: block;
            text-align: center;
            margin-top: var(--space-4, 16px);
            color: #999;
            text-decoration: none;
            font-size: var(--font-size-md, 13px);
        }

        .back-link:hover { color: #666; }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <svg class="icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
            </svg>
            <h1><?= trh('reset_title', 'Reset Password') ?></h1>
            <p><?= trh('reset_intro', 'Enter your new password below.') ?></p>
        </div>

        <div id="msg" class="msg"></div>

        <?php if (empty($token)): ?>
            <div class="msg error"><?= trh('reset_bad_link', 'Invalid or missing reset link. Please request a new one.') ?></div>
            <a href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>auth/forgot-password.php" class="back-link"><?= trh('reset_request_new', 'Request a new reset link') ?></a>
        <?php else: ?>
            <div id="formFields">
                <div class="form-group">
                    <label for="newPw"><?= trh('new_password', 'New Password') ?></label>
                    <input type="password" id="newPw" autocomplete="new-password" autofocus>
                </div>

                <div class="form-group">
                    <label for="confirmPw"><?= trh('reset_confirm_pw', 'Confirm Password') ?></label>
                    <input type="password" id="confirmPw" autocomplete="new-password">
                </div>

                <button type="button" class="submit-btn" id="submitBtn" onclick="resetPassword()"><?= trh('reset_submit', 'Reset Password') ?></button>
            </div>
            <a href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>auth/login.php" class="back-link"><?= trh('back_to_login', 'Back to login') ?></a>

            <script>
            document.querySelectorAll('input').forEach(input => {
                input.addEventListener('keydown', function(e) {
                    if (e.key === 'Enter') resetPassword();
                });
            });

            async function resetPassword() {
                const newPw = document.getElementById('newPw').value;
                const confirmPw = document.getElementById('confirmPw').value;
                const msgEl = document.getElementById('msg');
                const btn = document.getElementById('submitBtn');

                msgEl.className = 'msg';
                // No inline display here: it would beat the .msg.error / .msg.success rules, and no message could show again.

                if (!newPw || !confirmPw) {
                    msgEl.className = 'msg error';
                    msgEl.textContent = <?= trj('reset_err_both', 'Please fill in both fields.') ?>;
                    return;
                }

                if (newPw !== confirmPw) {
                    msgEl.className = 'msg error';
                    msgEl.textContent = <?= trj('reset_err_mismatch', 'Passwords do not match.') ?>;
                    return;
                }

                if (newPw.length < 8) {   // includes/password_policy.php has the full rule
                    msgEl.className = 'msg error';
                    msgEl.textContent = <?= trj('reset_err_short', 'Password must be at least 8 characters.') ?>;
                    return;
                }

                btn.disabled = true;
                btn.textContent = <?= trj('reset_working', 'Resetting...') ?>;

                try {
                    const resp = await fetch('<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>api/auth/reset_password.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            token: <?php echo json_encode($token); ?>,
                            new_password: newPw,
                            confirm_password: confirmPw
                        })
                    });
                    const data = await resp.json();

                    if (data.success) {
                        msgEl.className = 'msg success';
                        msgEl.textContent = <?= trj('reset_success', 'Password reset successfully. Redirecting to login...') ?>;
                        document.getElementById('formFields').style.display = 'none';
                        setTimeout(() => { window.location.href = '<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>auth/login.php'; }, 2000);
                    } else {
                        msgEl.className = 'msg error';
                        msgEl.textContent = data.error;
                        btn.disabled = false;
                        btn.textContent = <?= trj('reset_submit', 'Reset Password') ?>;
                    }
                } catch (e) {
                    msgEl.className = 'msg error';
                    msgEl.textContent = <?= trj('err_generic', 'Something went wrong. Please try again.') ?>;
                    btn.disabled = false;
                    btn.textContent = <?= trj('reset_submit', 'Reset Password') ?>;
                }
            }
            </script>
        <?php endif; ?>
    </div>
</body>
</html>
