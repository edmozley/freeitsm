<?php
/**
 * Force Password Change
 * Shown when a user's password has expired per the password policy
 */
session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/i18n_guarded.php';
i18nGuardedInit('auth');

// Must be logged in with expired password flag
if (!isset($_SESSION['analyst_id']) || empty($_SESSION['password_expired'])) {
    header('Location: ' . (defined('BASE_URL') ? BASE_URL : '/') . 'auth/login.php');
    exit;
}

$analyst_name = $_SESSION['analyst_name'] ?? 'Analyst';

// Once the password is changed: the page that sent them to sign in, or the landing page.
require_once __DIR__ . '/../includes/base_url.php';
require_once __DIR__ . '/../includes/login_return.php';
// Peeked, not used up, so reloading this page keeps it.
$afterChange = loginReturnPeek() ?? ((defined('BASE_URL') ? BASE_URL : '/') . 'index.php');
?>
<!DOCTYPE html>
<html lang="<?= trLocale() ?>">
<head>
    <?php require_once __DIR__ . '/../includes/csrf.php'; echo csrfHeadTags(); /* S4: this page skips functions.php */ ?>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle(null, tr('expired_title', 'Change Password'))); ?></title>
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

        .change-container {
            background: var(--surface, #fff);
            padding: 40px;
            border-radius: var(--radius-xl, 10px);
            box-shadow: var(--shadow-3, 0 10px 40px rgba(0, 0, 0, 0.2));
            /* Full width less a margin each side, so on a phone the card never
               touches the screen edges. */
            width: calc(100% - 2 * var(--space-5, 20px));
            max-width: 420px;
        }
        /* On a phone the 40px padding leaves the fields a narrow column. */
        @media (max-width: 480px) {
            .change-container { padding: var(--space-6, 24px) var(--space-5, 20px); }
        }

        .change-header {
            text-align: center;
            margin-bottom: var(--space-6, 24px);
        }

        .change-header .icon {
            width: 48px;
            height: 48px;
            color: #f59e0b;
            margin-bottom: var(--space-4, 16px);
        }

        .change-header h1 {
            color: #333;
            font-size: var(--font-size-4xl, 24px);
            margin-bottom: var(--space-2, 8px);
        }

        .change-header p {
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
            padding: 11px var(--space-3, 12px);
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

        .logout-link {
            display: block;
            text-align: center;
            margin-top: var(--space-4, 16px);
            color: #999;
            text-decoration: none;
            font-size: var(--font-size-md, 13px);
        }

        .logout-link:hover { color: #666; }
    </style>
</head>
<body>
    <div class="change-container">
        <div class="change-header">
            <svg class="icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path>
                <line x1="12" y1="9" x2="12" y2="13"></line>
                <line x1="12" y1="17" x2="12.01" y2="17"></line>
            </svg>
            <h1><?= trh('expired_heading', 'Password Expired') ?></h1>
            <p><?= trh('expired_intro', 'Your password has expired and must be changed before you can continue.') ?></p>
        </div>

        <div id="msg" class="msg"></div>

        <div class="form-group">
            <label for="currentPw"><?= trh('expired_current_pw', 'Current Password') ?></label>
            <input type="password" id="currentPw" autocomplete="current-password" autofocus>
        </div>

        <div class="form-group">
            <label for="newPw"><?= trh('new_password', 'New Password') ?></label>
            <input type="password" id="newPw" autocomplete="new-password">
        </div>

        <div class="form-group">
            <label for="confirmPw"><?= trh('expired_confirm_pw', 'Confirm New Password') ?></label>
            <input type="password" id="confirmPw" autocomplete="new-password">
        </div>

        <button type="button" class="submit-btn" id="submitBtn" onclick="changePassword()"><?= trh('expired_submit', 'Change Password') ?></button>
        <a href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>auth/analyst_logout.php" class="logout-link"><?= trh('expired_logout', 'Logout instead') ?></a>
    </div>

    <script>
    async function changePassword() {
        const msgEl = document.getElementById('msg');
        const btn = document.getElementById('submitBtn');
        msgEl.className = 'msg';
        // No inline display here: it would beat the .msg.error / .msg.success rules, and no message could show again.

        const current = document.getElementById('currentPw').value;
        const newPw = document.getElementById('newPw').value;
        const confirm = document.getElementById('confirmPw').value;

        if (!current || !newPw || !confirm) {
            msgEl.className = 'msg error';
            msgEl.textContent = <?= trj('expired_err_all', 'All fields are required') ?>;
            return;
        }

        btn.disabled = true;
        btn.textContent = <?= trj('expired_working', 'Changing...') ?>;

        try {
            const resp = await fetch('<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>api/myaccount/change_password.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    current_password: current,
                    new_password: newPw,
                    confirm_password: confirm
                })
            });
            const data = await resp.json();

            if (data.success) {
                msgEl.className = 'msg success';
                msgEl.textContent = <?= trj('expired_success', 'Password changed successfully. Redirecting...') ?>;
                setTimeout(() => { window.location.href = <?php echo json_encode($afterChange, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES); ?>; }, 1500);
            } else {
                msgEl.className = 'msg error';
                msgEl.textContent = data.error;
                btn.disabled = false;
                btn.textContent = <?= trj('expired_submit', 'Change Password') ?>;
            }
        } catch (e) {
            msgEl.className = 'msg error';
            msgEl.textContent = <?= trj('expired_err_failed', 'Failed to change password. Please try again.') ?>;
            btn.disabled = false;
            btn.textContent = <?= trj('expired_submit', 'Change Password') ?>;
        }
    }

    // Enter key submits
    document.querySelectorAll('input').forEach(input => {
        input.addEventListener('keydown', function(e) {
            if (e.key === 'Enter') changePassword();
        });
    });
    </script>
</body>
</html>
