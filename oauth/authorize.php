<?php
/**
 * MCP sign-in: the consent screen (MCP-OAuth-Design). An AI app sends the person here; they
 * sign in to FreeITSM the usual way (password, SSO, MFA - the login page returns them here),
 * see which app it is, where it will send them back to, and what it will be able to read, and
 * press Allow or Deny. Allow gives the app a one-use code (includes/mcp_oauth.php).
 *
 * TRAP: a request whose app or return address cannot be checked is answered on THIS page and
 * never redirected - sending an error to an unchecked address is an open redirect. The POST
 * re-checks everything the GET checked: the form's hidden fields are not trusted.
 *
 * TRAP: this is a page, not an endpoint - keep it out of api/. It needs the session and the
 * login round trip (auth/login.php's return), and api/oauth/ is CSRF-exempt.
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/i18n.php';
require_once '../includes/theme.php';
require_once '../includes/mcp_oauth.php';
I18n::initFromSession();
// TRAP: never inside another site's frame - a hidden Allow button there is clickjacking.
header('X-Frame-Options: DENY');
header("Content-Security-Policy: frame-ancestors 'none'");

$conn = connectToDatabase();
$M = fn(string $k, array $p = []) => htmlspecialchars(t('system.mcp_signin.' . $k, $p));
$problem = null;
$req = null;

if (!mcpOAuthEnabled($conn)) {
    $problem = t('system.mcp_signin.off');
} elseif (!isset($_SESSION['analyst_id'])) {
    // The login page brings them back here, query and all (includes/login_return.php).
    header('Location: ' . BASE_URL . 'auth/login.php');
    exit;
} else {
    $analystId = (int)$_SESSION['analyst_id'];
    $in = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
    try {
        $req = mcpOAuthCheckRequest($conn, $in);
    } catch (InvalidArgumentException $e) {
        [$code, $msg] = str_contains($e->getMessage(), '|') ? explode('|', $e->getMessage(), 2) : ['invalid_request', $e->getMessage()];
        if ($e->getCode() === 1) {
            // The app and its return address are known: the error goes back to the app.
            $c = mcpOAuthClient($conn, (string)($in['client_id'] ?? ''));
            $redirect = (string)($in['redirect_uri'] ?? '') ?: ($c['redirect_uris'][0] ?? '');
            if ($c && in_array($redirect, $c['redirect_uris'], true)) {
                header('Location: ' . mcpOAuthRedirectUrl($redirect, ['error' => $code, 'error_description' => $msg, 'state' => (string)($in['state'] ?? '')]));
                exit;
            }
        }
        $problem = $msg;
    }
    if ($req && !$problem && !mcpOAuthAnalystMay($conn, $analystId)) {
        $problem = t('system.mcp_signin.no_permission');
        mcpOAuthLog($conn, $analystId, 'refused_no_permission', ['app' => $req['client']['name']]);
    }
    if ($req && !$problem && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrfRequireWriteMethod();
        if (($_POST['decision'] ?? '') === 'allow') {
            $code = mcpOAuthIssueCode($conn, $req, $analystId);
            mcpOAuthLog($conn, $analystId, 'allowed', ['app' => $req['client']['name'], 'scopes' => implode(' ', $req['scopes'])]);
            header('Location: ' . mcpOAuthRedirectUrl($req['redirect_uri'], ['code' => $code, 'state' => $req['state']]));
        } else {
            mcpOAuthLog($conn, $analystId, 'denied', ['app' => $req['client']['name']]);
            header('Location: ' . mcpOAuthRedirectUrl($req['redirect_uri'], ['error' => 'access_denied', 'error_description' => 'The person said no.', 'state' => $req['state']]));
        }
        exit;
    }
}
$returnHost = $req ? (parse_url($req['redirect_uri'], PHP_URL_HOST) ?: $req['redirect_uri']) : '';
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="referrer" content="no-referrer">
    <title><?php echo $M('title'); ?></title>
    <link rel="icon" type="image/svg+xml" href="<?php echo BASE_URL; ?>favicon.svg">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/theme.css?v=32">
    <style>
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; background: var(--bg); color: var(--text);
               font-family: "Segoe UI", system-ui, -apple-system, Roboto, Arial, sans-serif; font-size: var(--font-size-lg, 14px); }
        .ms-card { width: 100%; max-width: 520px; margin: var(--space-6, 24px); background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-xl, 10px); overflow: hidden; }
        .ms-head { padding: 18px var(--space-6, 24px); background: var(--surface-2, var(--surface)); border-bottom: 1px solid var(--border); }
        .ms-head h1 { margin: 0; font-size: var(--font-size-2xl, 18px); }
        .ms-body { padding: var(--space-5, 20px) var(--space-6, 24px); line-height: 1.55; }
        .ms-body p { margin: 0 0 var(--space-3, 12px); }
        .ms-app { font-weight: 600; }
        .ms-list { margin: var(--space-2, 8px) 0 14px; padding-left: var(--space-5, 20px); }
        .ms-list li { margin: var(--space-1, 4px) 0; }
        .ms-note { font-size: var(--font-size-md, 13px); color: var(--text-muted); }
        .ms-addr { font-family: Consolas, monospace; font-size: var(--font-size-md, 13px); background: var(--surface-hover); padding: 1px 6px; border-radius: var(--radius-sm, 4px); word-break: break-all; }
        .ms-actions { display: flex; justify-content: flex-end; gap: 10px; padding: 14px var(--space-6, 24px); border-top: 1px solid var(--border); background: var(--surface-2, var(--surface)); }
        .ms-btn { padding: var(--space-2, 8px) 18px; border-radius: var(--radius-md, 6px); border: 1px solid var(--border); background: var(--surface); color: var(--text); font-size: var(--font-size-lg, 14px); cursor: pointer; }
        .ms-btn.primary { background: var(--accent); border-color: var(--accent); color: var(--accent-contrast, #fff); }
        .ms-problem { color: var(--danger-text); }
    </style>
</head>
<body>
    <div class="ms-card">
        <div class="ms-head"><h1><?php echo $M('title'); ?></h1></div>
        <?php if ($problem !== null): ?>
            <div class="ms-body">
                <p class="ms-problem"><?php echo htmlspecialchars($problem); ?></p>
                <p class="ms-note"><?php echo $M('problem_help'); ?></p>
            </div>
        <?php else: ?>
            <form method="post" action="">
                <div class="ms-body">
                    <p><?php echo str_replace('%%APP%%', '<span class="ms-app">' . htmlspecialchars($req['client']['name']) . '</span>', $M('lead', ['app' => '%%APP%%'])); ?></p>
                    <p><?php echo $M('can'); ?></p>
                    <ul class="ms-list">
                        <?php foreach ($req['scopes'] as $s): ?><li><?php echo $M('scope_' . str_replace('.', '_', $s)); ?></li><?php endforeach; ?>
                    </ul>
                    <p class="ms-note"><?php echo $M('only_you'); ?></p>
                    <p class="ms-note"><?php echo $M('return_to'); ?> <span class="ms-addr"><?php echo htmlspecialchars($returnHost); ?></span></p>
                    <?php if ($req['client']['source'] === 'cimd'): ?>
                        <p class="ms-note"><?php echo $M('identifies_as'); ?> <span class="ms-addr"><?php echo htmlspecialchars($req['client']['client_id']); ?></span></p>
                    <?php endif; ?>
                    <p class="ms-note"><?php echo $M('end_later'); ?></p>
                </div>
                <?php foreach (['response_type', 'client_id', 'redirect_uri', 'code_challenge', 'code_challenge_method', 'scope', 'state', 'resource'] as $f): ?>
                    <?php if (isset($_GET[$f]) || isset($_POST[$f])): ?><input type="hidden" name="<?php echo $f; ?>" value="<?php echo htmlspecialchars((string)($_POST[$f] ?? $_GET[$f])); ?>"><?php endif; ?>
                <?php endforeach; ?>
                <input type="hidden" name="_csrf_token" value="<?php echo htmlspecialchars(csrfToken()); ?>">
                <div class="ms-actions">
                    <button type="submit" name="decision" value="deny" class="ms-btn"><?php echo $M('deny'); ?></button>
                    <button type="submit" name="decision" value="allow" class="ms-btn primary"><?php echo $M('allow'); ?></button>
                </div>
            </form>
        <?php endif; ?>
    </div>
</body>
</html>
