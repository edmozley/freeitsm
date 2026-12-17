<?php
/**
 * Self-Service Portal Registration Page
 */
session_start();

if (isset($_SESSION['ss_user_id'])) {
    header('Location: index.php');
    exit;
}

require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/branding.php';   // the organisation's logo (GH #87)
require_once '../includes/self_service.php';
require_once '../includes/i18n.php';
I18n::initFromSession();

// If self-registration isn't enabled, there's no page to show — send them to login.
try {
    if (!selfServiceRegistrationEnabled(connectToDatabase())) {
        header('Location: login.php');
        exit;
    }
} catch (Exception $e) {
    header('Location: login.php');
    exit;
}

$translationNamespaces = ['common', 'self-service'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(t('self-service.register.title')); ?></title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
            padding: var(--space-5, 20px);
        }
        .login-container {
            background: white;
            padding: 40px;
            border-radius: var(--radius-xl, 10px);
            box-shadow: 0 10px 40px rgba(0, 0, 0, 0.2);
            width: 100%;
            max-width: 400px;
        }
        .login-header {
            text-align: center;
            margin-bottom: 30px;
        }
        .login-header img {
            width: 250px;
            /* Capped for the same reason as login.php: this logo is replaceable,
               and a customer's own file at 600px would push the card wider than
               the phone. */
            max-width: 100%;
            height: auto;
            margin-bottom: 25px;
        }
        .login-header h1 {
            color: #333;
            font-size: var(--font-size-4xl, 24px);
            margin-bottom: 6px;
        }
        .login-header p {
            color: #888;
            font-size: var(--font-size-lg, 14px);
        }
        .form-group {
            margin-bottom: var(--space-5, 20px);
        }
        .form-group label {
            display: block;
            margin-bottom: var(--space-2, 8px);
            color: #333;
            font-weight: 500;
        }
        .form-group input {
            width: 100%;
            padding: var(--space-3, 12px);
            border: 1px solid #ddd;
            border-radius: 5px;
            /* 16px, ungated — see login.php for the reasoning. iOS zooms on any
               field under 16px and stays zoomed, and it depends on the DEVICE,
               not the viewport width, so a phone breakpoint would miss a handset
               held sideways. All four fields here come through this one rule. */
            font-size: var(--font-size-xl, 16px);
            transition: border-color 0.3s;
        }
        .form-group input:focus {
            outline: none;
            border-color: #667eea;
        }
        .form-hint {
            font-size: var(--font-size-sm, 12px);
            color: #999;
            margin-top: var(--space-1, 4px);
        }
        .error-message {
            background: #fee;
            color: #c33;
            padding: var(--space-3, 12px);
            border-radius: 5px;
            margin-bottom: var(--space-5, 20px);
            font-size: var(--font-size-lg, 14px);
            border-left: 4px solid #c33;
            display: none;
        }
        .success-message {
            background: #d4edda;
            color: #155724;
            padding: var(--space-3, 12px);
            border-radius: 5px;
            margin-bottom: var(--space-5, 20px);
            font-size: var(--font-size-lg, 14px);
            border-left: 4px solid #155724;
            display: none;
        }
        .login-button {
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
        .login-button:hover { transform: translateY(-2px); }
        .login-button:active { transform: translateY(0); }
        .login-button:disabled { opacity: 0.7; cursor: not-allowed; transform: none; }
        .login-links {
            text-align: center;
            margin-top: var(--space-5, 20px);
            font-size: var(--font-size-lg, 14px);
        }
        .login-links a {
            color: #667eea;
            text-decoration: none;
        }
        .login-links a:hover { text-decoration: underline; }
    </style>
</head>
<body>
    <div class="login-container">
        <div class="login-header">
            <img src="<?php echo htmlspecialchars(brandingLogoUrl()); ?>" alt="Company Logo">
            <h1><?php echo htmlspecialchars(t('self-service.register.heading')); ?></h1>
            <p><?php echo htmlspecialchars(t('self-service.register.subtitle')); ?></p>
        </div>

        <div class="error-message" id="errorMsg"></div>
        <div class="success-message" id="successMsg"></div>

        <form id="registerForm" onsubmit="return handleRegister(event)">
            <div class="form-group">
                <label for="email"><?php echo htmlspecialchars(t('self-service.register.email')); ?></label>
                <input type="email" id="email" required autofocus autocomplete="email">
            </div>
            <div class="form-group">
                <label for="displayName"><?php echo htmlspecialchars(t('self-service.register.full_name')); ?></label>
                <input type="text" id="displayName" required autocomplete="name">
            </div>
            <div class="form-group">
                <label for="password"><?php echo htmlspecialchars(t('self-service.register.password')); ?></label>
                <input type="password" id="password" required minlength="8" autocomplete="new-password">
                <div class="form-hint"><?php echo htmlspecialchars(t('self-service.register.password_hint')); ?></div>
            </div>
            <div class="form-group">
                <label for="confirmPassword"><?php echo htmlspecialchars(t('self-service.register.confirm_password')); ?></label>
                <input type="password" id="confirmPassword" required minlength="8" autocomplete="new-password">
            </div>
            <button type="submit" class="login-button" id="registerBtn"><?php echo htmlspecialchars(t('self-service.register.submit')); ?></button>
        </form>

        <div class="login-links">
            <a href="login.php"><?php echo htmlspecialchars(t('self-service.register.have_account')); ?></a>
        </div>
    </div>

    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <script>
    async function handleRegister(e) {
        e.preventDefault();
        const btn = document.getElementById('registerBtn');
        const errEl = document.getElementById('errorMsg');
        const successEl = document.getElementById('successMsg');
        errEl.style.display = 'none';
        successEl.style.display = 'none';

        const password = document.getElementById('password').value;
        const confirmPassword = document.getElementById('confirmPassword').value;

        if (password !== confirmPassword) {
            errEl.textContent = t('self-service.register.passwords_mismatch');
            errEl.style.display = 'block';
            return;
        }

        btn.disabled = true;
        btn.textContent = t('self-service.register.creating');

        try {
            const resp = await fetch('../api/self-service/register.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    email: document.getElementById('email').value.trim(),
                    display_name: document.getElementById('displayName').value.trim(),
                    password: password,
                    confirm_password: confirmPassword
                })
            });
            const data = await resp.json();
            if (data.success && data.pending) {
                // Verification required — email sent. Show the message, hide the form.
                document.getElementById('registerForm').style.display = 'none';
                successEl.textContent = data.message || 'Check your inbox to confirm your account.';
                successEl.style.display = 'block';
            } else if (data.success) {
                window.location.href = 'index.php';
            } else {
                errEl.textContent = data.error;
                errEl.style.display = 'block';
                btn.disabled = false;
                btn.textContent = t('self-service.register.submit');
            }
        } catch (err) {
            errEl.textContent = t('self-service.register.register_failed');
            errEl.style.display = 'block';
            btn.disabled = false;
            btn.textContent = t('self-service.register.submit');
        }
    }
    </script>
</body>
</html>
