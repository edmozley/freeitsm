<?php
// FIRST: this page loads an includes/ file before config.php, so the version guard
// must run before that file is read - see includes/php_version_guard.php.
require_once __DIR__ . '/../includes/php_version_guard.php';
/**
 * Self-Service Portal - How AI is used (Enterprise readiness roadmap item 5, stage 2).
 *
 * The AI facts of System -> Trust Center, worded for the people the team supports, read
 * from the settings as the page opens - includes/portal_ai_page.php decides what is shown
 * (AI facts only, never the security half). Off unless an administrator switches it on.
 *
 * TRAP: the guard runs BEFORE the header (see my-equipment.php) - a hidden nav link is not
 * a permission, and after the header the redirect has nothing to send.
 *
 * @wiki AI-Transparency
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/portal_ai_page.php';

if (empty($_SESSION['ss_user_id'])) {
    header('Location: login.php');
    exit;
}
$aiConn = connectToDatabase();
if (!portalAiPageAllowed($aiConn)) {
    header('Location: index.php');
    exit;
}

$pageTitleKey = 'self-service.ai_page.title';
$activeNav    = 'ai';
$translationNamespaces = ['common', 'self-service'];

$pageStyles = <<<'CSS'
.aip-wrap { width: 100%; max-width: 880px; box-sizing: border-box; padding: var(--space-6, 24px) var(--space-6, 24px) var(--space-8, 32px); }
.aip-wrap h1 { font-size: var(--font-size-4xl, 24px); font-weight: 600; margin: 0 0 var(--space-1, 4px); color: var(--text, #333); }
.aip-sub { color: var(--text-muted, #666); font-size: var(--font-size-lg, 14px); margin: 0 0 var(--space-5, 20px); line-height: 1.55; }
.aip-card { background: var(--surface, #fff); border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-lg, 8px); padding: var(--space-4, 16px); margin-bottom: var(--space-4, 16px); }
.aip-card h2 { font-size: var(--font-size-xl, 16px); font-weight: 600; margin: 0 0 var(--space-3, 12px); color: var(--text, #333); }
.aip-card p { margin: 0 0 var(--space-3, 12px); font-size: var(--font-size-md, 13px); color: var(--text, #333); line-height: 1.55; }
.aip-table { width: 100%; border-collapse: collapse; font-size: var(--font-size-md, 13px); }
.aip-table th { text-align: left; font-weight: 600; color: var(--text-muted, #666); padding: var(--space-1, 4px) var(--space-2, 8px); border-bottom: 1px solid var(--border, #e5e7eb); }
.aip-table td { padding: var(--space-1, 4px) var(--space-2, 8px); border-bottom: 1px solid var(--border, #e5e7eb); color: var(--text, #333); word-break: break-word; }
.aip-table tr:last-child td { border-bottom: 0; }
.aip-lines { list-style: none; margin: 0; padding: 0; }
.aip-lines li { position: relative; padding: var(--space-1, 4px) 0 var(--space-1, 4px) var(--space-5, 20px); font-size: var(--font-size-md, 13px); color: var(--text, #333); line-height: 1.5; }
.aip-lines li::before { content: ""; position: absolute; left: var(--space-1, 4px); top: 11px; width: 8px; height: 8px; border-radius: 50%; background: var(--text-dim, #999); }
.aip-lines li.ok::before { background: var(--success-accent, #16a34a); }
.aip-foot { color: var(--text-muted, #666); font-size: var(--font-size-sm, 12px); line-height: 1.55; }
@media (max-width: 640px) {
    .aip-wrap { padding: var(--space-4, 16px); }
    .aip-table th:nth-child(3), .aip-table td:nth-child(3) { display: none; }
}
CSS;

require_once __DIR__ . '/includes/header.php';

// TRAP: read the facts AFTER the header - it is what loads the translations (and the
// portal person's language), and the facts are worded through t(). Read before it, every
// call failed with "undefined function t()" and the page said it could not be read.
$aiFacts = null;
try {
    $aiFacts = portalAiPageFacts($aiConn);
} catch (Throwable $e) {
    error_log('self-service/ai.php: ' . $e->getMessage());   // shown as "could not read" below
}
?>
    <div class="aip-wrap">
        <h1><?php echo htmlspecialchars(t('self-service.ai_page.title')); ?></h1>
        <p class="aip-sub"><?php echo htmlspecialchars(t('self-service.ai_page.intro')); ?></p>

        <?php if (!$aiFacts): ?>
            <div class="aip-card"><p><?php echo htmlspecialchars(t('self-service.ai_page.could_not_read')); ?></p></div>
        <?php else: ?>
            <div class="aip-card">
                <h2><?php echo htmlspecialchars(t('self-service.ai_page.features_heading')); ?></h2>
                <?php if (!$aiFacts['features']): ?>
                    <p><?php echo htmlspecialchars(t('self-service.ai_page.features_none')); ?></p>
                <?php else: ?>
                    <p><?php echo htmlspecialchars(t('self-service.ai_page.features_on')); ?></p>
                    <table class="aip-table">
                        <thead><tr>
                            <th><?php echo htmlspecialchars(t('self-service.ai_page.col_feature')); ?></th>
                            <th><?php echo htmlspecialchars(t('self-service.ai_page.col_provider')); ?></th>
                            <th><?php echo htmlspecialchars(t('self-service.ai_page.col_model')); ?></th>
                            <th><?php echo htmlspecialchars(t('self-service.ai_page.col_host')); ?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($aiFacts['features'] as $f): ?>
                            <tr>
                                <td><?php echo htmlspecialchars((string)$f['label']); ?></td>
                                <td><?php echo htmlspecialchars((string)$f['provider']); ?></td>
                                <td><?php echo htmlspecialchars((string)$f['model']); ?></td>
                                <td><?php echo htmlspecialchars((string)$f['host']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>

            <div class="aip-card">
                <h2><?php echo htmlspecialchars(t('self-service.ai_page.info_heading')); ?></h2>
                <ul class="aip-lines">
                    <?php foreach ($aiFacts['lines'] as $l): ?>
                        <li class="<?php echo $l['state'] === 'ok' ? 'ok' : 'info'; ?>"><?php echo htmlspecialchars($l['text']); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>

            <p class="aip-foot"><?php echo htmlspecialchars(t('self-service.ai_page.footer')); ?></p>
        <?php endif; ?>
    </div>
<?php
require_once __DIR__ . '/includes/footer.php';
