<?php
/**
 * System — Integrations landing.
 *
 * The provider grid. One card today (Jira); GitHub, GitLab and Azure DevOps land
 * here as soon as their connectors exist, with no change to this page — the grid
 * is rendered from integrationsAvailableProviders().
 *
 * Deliberately NOT showing "coming soon" cards for unbuilt providers. A page that
 * grows beats a page of promises, especially in a repo people read before they
 * install.
 *
 * Each card links to /system/integrations/<key>, which .htaccess rewrites to
 * provider.php.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/i18n.php';
require_once '../../includes/timezone.php';
I18n::initFromSession();
Tz::init();
require_once '../../includes/functions.php';
require_once '../../includes/theme.php';
require_once '../../includes/integrations/integrations.php';

$current_page = 'integrations';
require_once __DIR__ . '/../includes/page_gate.php';
$path_prefix  = '../../';
$translationNamespaces = ['common', 'system'];

$conn = connectToDatabase();

$providers  = integrationsAvailableProviders();
$schemaOk   = integrationsSchemaReady($conn);

// Connection counts per provider, so a card can say "2 connections" rather than
// making the admin click in to find out.
//
// ⚠️ Not every provider stores its connections in the same table. Trackers use
// `integration_connections`; a messaging-kind provider (Slack) is a channel and
// lives in `messaging_channels`. Counting only the first table would show Slack
// as permanently "Not set up" however many workspaces were connected.
$counts = [];
if ($schemaOk) {
    try {
        foreach ($conn->query("SELECT provider, COUNT(*) c FROM integration_connections GROUP BY provider") as $r) {
            $counts[$r['provider']] = (int) $r['c'];
        }
    } catch (Exception $e) {
        $counts = [];
    }
}
foreach ($providers as $pk => $pmeta) {
    if (($pmeta['kind'] ?? 'tracker') !== 'messaging') {
        continue;
    }
    try {
        $st = $conn->prepare("SELECT COUNT(*) FROM messaging_channels WHERE provider = ?");
        $st->execute([$pk]);
        $counts[$pk] = (int) $st->fetchColumn();
    } catch (Exception $e) {
        // messaging_channels absent on a part-migrated install → leave it unset,
        // which the card renders as "Not set up".
    }
}

// An extractor has no "connections" to count — there is one endpoint and it is
// either pointed somewhere or it is not.
require_once dirname(__DIR__, 2) . '/includes/search/tika.php';
foreach ($providers as $pk => $pmeta) {
    if (($pmeta['kind'] ?? 'tracker') !== 'extractor') continue;
    try { $counts[$pk] = tikaConfigured($conn) ? 1 : 0; }
    catch (Exception $e) { $counts[$pk] = 0; }
}

// Monitoring (Zabbix) is the same shape: one token, made or not.
require_once dirname(__DIR__, 2) . '/includes/integrations/zabbix.php';
foreach ($providers as $pk => $pmeta) {
    if (($pmeta['kind'] ?? 'tracker') !== 'monitoring') continue;
    try { $counts[$pk] = zabbixConfigured($conn) ? 1 : 0; }
    catch (Exception $e) { $counts[$pk] = 0; }
}

// Teams channel alerts: one connection per channel with an address.
require_once dirname(__DIR__, 2) . '/includes/integrations/msteams.php';
foreach ($providers as $pk => $pmeta) {
    if (($pmeta['kind'] ?? 'tracker') !== 'alerts') continue;
    $counts[$pk] = msteamsChannelCount($conn);
}

// Telephony (3CX) too: one token, made or not.
require_once dirname(__DIR__, 2) . '/includes/integrations/threecx.php';
foreach ($providers as $pk => $pmeta) {
    if (($pmeta['kind'] ?? 'tracker') !== 'telephony') continue;
    try { $counts[$pk] = threecxConfigured($conn) ? 1 : 0; }
    catch (Exception $e) { $counts[$pk] = 0; }
}

// Microsoft 365 (GH #263): what FreeITSM reads from a Microsoft tenant - importing
// from Entra ID and Intune - in one entry, microsoft365/. Set up when either is.
$entraImporting = false;
try {
    $entraImporting = (bool)$conn->query(
        "SELECT 1 FROM auth_providers WHERE protocol = 'oidc' AND sync_enabled = 1 LIMIT 1"
    )->fetchColumn();
} catch (Exception $e) {
    // Not verified yet: reads as not configured.
}
// Intune counts only while Assets is switched on - it brings devices in as assets.
$intuneSet = false;
if (moduleIsEnabled($conn, 'assets')) try {
    $intuneSet = (int)$conn->query(
        "SELECT COUNT(*) FROM system_settings
          WHERE setting_key IN ('intune_tenant_id', 'intune_client_id', 'intune_client_secret')
            AND setting_value IS NOT NULL AND TRIM(setting_value) <> ''"
    )->fetchColumn() === 3;
} catch (Exception $e) {
    // Reads as not configured.
}
$ms365Set = $entraImporting || $intuneSet;
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('system', t('system.integrations.title'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../../assets/css/integrations.css?v=4">
    <style>
        /* Only the card grid — the container, title and warning come from
           integrations.css, shared with the provider and Slack pages. */
        .provider-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
            gap: var(--space-4, 16px);
            /* The gap under the title comes from .sys-page-head (20px). */
        }
        .provider-card {
            display: block;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius-xl, 10px);
            padding: var(--space-5, 20px);
            text-decoration: none;
            box-shadow: var(--shadow);
            transition: border-color .15s ease, transform .15s ease;
        }
        .provider-card:hover { border-color: var(--sys-accent); transform: translateY(-2px); }
        .provider-card h3 { margin: 0 0 6px; font-size: var(--font-size-2xl, 18px); font-weight: 600; color: var(--text); }
        .provider-card p  { margin: 0; font-size: var(--font-size-md, 13px); color: var(--text-muted); line-height: 1.5; }
        .provider-icon {
            width: 34px; height: 34px; margin-bottom: var(--space-3, 12px);
            color: var(--sys-accent);
        }
        .provider-count {
            display: inline-block; margin-top: var(--space-3, 12px);
            font-size: var(--font-size-sm, 12px); font-weight: 600;
            padding: 3px 9px; border-radius: 20px;
            background: var(--sys-accent-soft); color: var(--sys-accent);
        }
        .provider-count.is-none { background: var(--surface-2); color: var(--text-faint); }
    </style>
    <!-- Mobile layer LAST, after this page's own <style> (Techniques §9). -->
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=219">
</head>
<body data-mobile-module="system" data-mobile-page="integrations">
    <?php include '../includes/header.php'; ?>

    <?php /* .sys-page (assets/css/system-page.css) owns the gutter and the title;
             integrations.css still styles .int-container for the provider pages. */ ?>
    <div class="int-container sys-page">
        <div class="sys-page-head"><div>
            <h1 class="sys-title"><?php echo htmlspecialchars(t('system.integrations.title')); ?></h1>
            <p class="sys-subtitle"><?php echo htmlspecialchars(t('system.integrations.subtitle')); ?></p>
        </div></div>

        <?php if (!$schemaOk): ?>
            <div class="setup-warning">
                <?php echo htmlspecialchars(t('system.integrations.needs_db_verify')); ?>
            </div>
        <?php endif; ?>

        <div class="provider-grid">
            <?php foreach ($providers as $key => $meta): ?>
                <?php $n = $counts[$key] ?? 0; ?>
                <a class="provider-card" href="<?php echo htmlspecialchars($key); ?>">
                    <svg class="provider-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"
                         fill="none" stroke="currentColor" stroke-width="1.7"
                         stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"></path>
                        <path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"></path>
                    </svg>
                    <h3><?php echo htmlspecialchars($meta['name']); ?></h3>
                    <p><?php echo htmlspecialchars(t($meta['blurb'])); ?></p>
                    <span class="provider-count <?php echo $n === 0 ? 'is-none' : ''; ?>">
                        <?php
                        // "3 connections" is the tracker/messaging shape. An
                        // extractor (or a monitoring feed, or a phone system) is one endpoint, so it reads as a state.
                        if (in_array($meta['kind'] ?? 'tracker', ['extractor', 'monitoring', 'telephony'], true)) {
                            echo htmlspecialchars($n > 0
                                ? t('system.integrations.configured')
                                : t('system.integrations.not_configured'));
                        } else {
                            echo htmlspecialchars($n === 1
                                ? t('system.integrations.one_connection')
                                : str_replace('{n}', (string)$n, t('system.integrations.n_connections')));
                        }
                        ?>
                    </span>
                </a>
            <?php endforeach; ?>
            <a class="provider-card" href="microsoft365/">
                <svg class="provider-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"
                     fill="none" stroke="currentColor" stroke-width="1.7"
                     stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"></path>
                    <path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"></path>
                </svg>
                <h3>Microsoft 365</h3>
                <p><?php echo htmlspecialchars(t('system.integrations.ms365_blurb')); ?></p>
                <span class="provider-count <?php echo $ms365Set ? '' : 'is-none'; ?>">
                    <?php echo htmlspecialchars(t($ms365Set ? 'system.integrations.configured' : 'system.integrations.not_configured')); ?>
                </span>
            </a>
        </div>
    </div>
    <script src="../../assets/js/mobile.js?v=103"></script>
</body>
</html>
