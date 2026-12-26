<?php
// FIRST: this page loads an includes/ file before config.php, so the version guard
// must run before that file is read - see includes/php_version_guard.php.
require_once __DIR__ . '/../includes/php_version_guard.php';
/**
 * Self-Service Portal - News (wiki News-Design, mock-up 2).
 *
 *   news.php            every story this person may see: pinned first, then newest, by topic
 *   news.php?id=N       one story, drawn by assets/js/news-story.js (the editor draws it with the
 *                       same code), with "I've read this" when it asks
 *
 * Who may see what is NewsService's decision (forUser / storyForUser), for this person, on the
 * server: a story they may not see is never sent to their browser. Opening a story records the
 * read.
 *
 * TRAP: the guard runs BEFORE the header (see my-equipment.php) - a hidden nav link is not a
 * permission, and after the header the redirect has nothing to send.
 *
 * @wiki News
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/news.php';

if (empty($_SESSION['ss_user_id'])) {
    header('Location: login.php');
    exit;
}
$nwConn = connectToDatabase();
if (!portalModuleOn('news') || !NewsService::ready($nwConn)) {
    header('Location: index.php');
    exit;
}
$nwUser = (int)$_SESSION['ss_user_id'];
$nwId = (int)($_GET['id'] ?? 0);
$nwTopic = (int)($_GET['topic'] ?? 0);
$nwStory = $nwId ? NewsService::storyForUser($nwConn, $nwUser, $nwId) : null;
$nwList = $nwId ? [] : NewsService::forUser($nwConn, $nwUser, ['topic_id' => $nwTopic, 'limit' => 100]);
$nwTopics = $nwId ? [] : array_values(array_filter(NewsService::topics($nwConn, true), function ($t) use ($nwConn, $nwUser) {
    return (bool)NewsService::forUser($nwConn, $nwUser, ['topic_id' => $t['id'], 'limit' => 1]);
}));

$pageTitleKey = 'news.portal.title';
$activeNav    = 'news';
$translationNamespaces = ['common', 'self-service', 'news'];
$pageHead = '<link rel="stylesheet" href="../assets/css/news-story.css?v=1">';

$pageStyles = <<<'CSS'
.nwp-wrap { width: 100%; max-width: 1100px; box-sizing: border-box; margin: 0 auto; padding: var(--space-6, 24px) var(--space-6, 24px) var(--space-8, 32px); }
.nwp-wrap h1.nwp-h { font-size: var(--font-size-4xl, 24px); font-weight: 600; margin: 0 0 var(--space-4, 16px); color: var(--text, #333); }
.nwp-topics { display: flex; flex-wrap: wrap; gap: var(--space-2, 8px); margin-bottom: var(--space-5, 20px); }
.nwp-topics a { padding: var(--space-1, 4px) var(--space-3, 12px); border-radius: var(--radius-pill, 999px); border: 1px solid var(--border, #e5e7eb); color: var(--text, #333);
    text-decoration: none; font-size: var(--font-size-md, 13px); background: var(--surface, #fff); }
.nwp-topics a.active { background: var(--ss-accent, #0078d4); color: var(--ss-on-accent, #fff); border-color: var(--ss-accent, #0078d4); }
.nwp-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: var(--space-4, 16px); }
.nwp-card { display: flex; flex-direction: column; background: var(--surface, #fff); border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-xl, 10px);
    overflow: hidden; text-decoration: none; color: var(--text, #333); transition: transform 0.15s, box-shadow 0.15s; }
.nwp-card:hover { transform: translateY(-2px); box-shadow: var(--shadow-2, 0 6px 18px rgba(0, 0, 0, 0.1)); }
.nwp-card-img { height: 170px; background: linear-gradient(135deg, var(--nwh-a1, var(--ss-accent, #0078d4)), var(--nwh-a2, var(--ss-accent-hover, #005a9e))); background-size: cover; background-position: center; position: relative; }
.nwp-card-body { padding: var(--space-4, 16px); display: flex; flex-direction: column; gap: var(--space-2, 8px); flex: 1 1 auto; }
.nwp-card-kicker { font-size: var(--font-size-xs, 11px); font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: var(--text-muted, #666); display: flex; gap: var(--space-2, 8px); align-items: center; flex-wrap: wrap; }
.nwp-card-title { font-size: var(--font-size-2xl, 18px); font-weight: 700; line-height: 1.3; }
.nwp-card-sum { color: var(--text-muted, #666); font-size: var(--font-size-lg, 14px); line-height: 1.5; }
.nwp-card-date { margin-top: auto; color: var(--text-muted, #666); font-size: var(--font-size-sm, 12px); }
.nwp-flag { display: inline-block; padding: 0 var(--space-2, 8px); border-radius: var(--radius-pill, 999px); font-size: var(--font-size-xs, 11px); font-weight: 700; line-height: 1.8;
    background: var(--ss-accent, #0078d4); color: var(--ss-on-accent, #fff); }
.nwp-flag.soft { background: var(--ss-accent-soft, #e8f1fb); color: var(--ss-accent, #0078d4); }
.nwp-dot { width: 8px; height: 8px; border-radius: var(--radius-pill, 999px); display: inline-block; background: var(--nwp-dot, var(--ss-accent, #0078d4)); }
.nwp-back { display: inline-block; margin-bottom: var(--space-4, 16px); color: var(--text-muted, #666); text-decoration: none; font-size: var(--font-size-md, 13px); }
.nwp-empty { padding: var(--space-8, 32px); text-align: center; color: var(--text-muted, #666); background: var(--surface, #fff); border: 1px dashed var(--border, #e5e7eb); border-radius: var(--radius-xl, 10px); }
@media (max-width: 640px) { .nwp-wrap { padding: var(--space-4, 16px); } }
CSS;

require_once __DIR__ . '/includes/header.php';
$nwH = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES); };
?>
<div class="nwp-wrap">
<?php if ($nwId): ?>
    <a class="nwp-back" href="news.php">&larr; <?php echo $nwH(t('news.portal.back')); ?></a>
    <?php if (!$nwStory): ?>
    <div class="nwp-empty"><?php echo $nwH(t('news.portal.not_found')); ?></div>
    <?php else: ?>
    <div id="nwpStory"></div>
    <script src="../assets/js/news-story.js?v=1"></script>
    <script>
    // TRAP: after DOMContentLoaded - the portal loads i18n.js in its footer, below this script,
    // and the story's words (Add to calendar, I've read this) come through window.t().
    document.addEventListener('DOMContentLoaded', function () {
        var story = <?php echo json_encode($nwStory, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
        NewsStory.render(document.getElementById('nwpStory'), story, {
            mode: 'view',
            imageUrl: function (id) { return 'news-image.php?id=' + encodeURIComponent(id); },
            icsUrl: function (i) { return 'news-ics.php?id=' + story.id + '&block=' + i; },
            onConfirm: function () {
                return fetch('../api/self-service/news.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ action: 'confirm', id: story.id }) }).then(function (r) { return r.json(); })
                    .then(function (r) { if (!r.success) throw new Error(r.error); return r.confirmed_utc; });
            }
        });
    });
    </script>
    <?php endif; ?>
<?php else: ?>
    <h1 class="nwp-h"><?php echo $nwH(t('news.portal.title')); ?></h1>
    <?php if ($nwTopics): ?>
    <div class="nwp-topics">
        <a href="news.php" class="<?php echo $nwTopic ? '' : 'active'; ?>"><?php echo $nwH(t('news.portal.all')); ?></a>
        <?php foreach ($nwTopics as $t): ?>
        <a href="news.php?topic=<?php echo (int)$t['id']; ?>" class="<?php echo $nwTopic === $t['id'] ? 'active' : ''; ?>"><?php echo $nwH($t['name']); ?></a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if (!$nwList): ?>
    <div class="nwp-empty"><?php echo $nwH(t('news.portal.none')); ?></div>
    <?php else: ?>
    <div class="nwp-grid">
        <?php foreach ($nwList as $s): ?>
        <a class="nwp-card" href="news.php?id=<?php echo (int)$s['id']; ?>">
            <div class="nwp-card-img" style="<?php echo $nwH(NewsService::paletteStyle($s['palette'], $s['topic']) . ($s['image_id'] ? "; background-image:url('news-image.php?id=" . (int)$s['image_id'] . "')" : '')); ?>"></div>
            <div class="nwp-card-body">
                <div class="nwp-card-kicker">
                    <?php if ($s['topic']): ?><span class="nwp-dot" style="--nwp-dot:<?php echo $nwH($s['topic']['colour']); ?>"></span><?php echo $nwH($s['topic']['name']); ?><?php endif; ?>
                    <?php if ($s['is_pinned']): ?><span class="nwp-flag"><?php echo $nwH(t('news.story.pinned')); ?></span><?php endif; ?>
                    <?php if ($s['confirm_required'] && !$s['is_confirmed']): ?><span class="nwp-flag"><?php echo $nwH(t('news.portal.confirm_needed')); ?></span>
                    <?php elseif (!$s['is_read']): ?><span class="nwp-flag soft"><?php echo $nwH(t('news.portal.unread')); ?></span><?php endif; ?>
                </div>
                <div class="nwp-card-title"><?php echo $nwH($s['title']); ?></div>
                <?php if ($s['summary']): ?><div class="nwp-card-sum"><?php echo $nwH($s['summary']); ?></div><?php endif; ?>
                <div class="nwp-card-date" data-utc="<?php echo $nwH($s['live_from_utc']); ?>"></div>
            </div>
        </a>
        <?php endforeach; ?>
    </div>
    <script>
    document.querySelectorAll('.nwp-card-date[data-utc]').forEach(function (el) {
        var d = window.parseUTCDate ? window.parseUTCDate(el.dataset.utc) : new Date(el.dataset.utc.replace(' ', 'T') + 'Z');
        if (d && !isNaN(d)) el.textContent = d.toLocaleDateString(document.documentElement.lang || undefined, window.tzOpts ? window.tzOpts({ day: 'numeric', month: 'short', year: 'numeric' }) : { day: 'numeric', month: 'short', year: 'numeric' });
    });
    </script>
    <?php endif; ?>
<?php endif; ?>
</div>
<?php require_once __DIR__ . '/includes/footer.php';
