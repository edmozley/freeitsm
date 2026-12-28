<?php
// FIRST: this page loads an includes/ file before config.php, so the version guard
// must run before that file is read - see includes/php_version_guard.php.
require_once __DIR__ . '/../includes/php_version_guard.php';
/**
 * Self-Service Portal - Links (discussion #599, wiki Shared-Links-Design stage 1).
 *
 * The links IT shares with the rest of the organisation (System -> Links, "Self-service portal"
 * or "Both"): grouped under their headings, each with its icon, name and description, opened in
 * a new tab. Who sees which is appLinksForPortalUser()'s decision - this person's company, and
 * any locations or departments a link is aimed at. A person with none is sent home.
 *
 * @wiki Shared-Links-Design
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/app_links.php';

if (empty($_SESSION['ss_user_id'])) {
    header('Location: login.php');
    exit;
}
$plConn = connectToDatabase();
$plMine = appLinksForPortalUser($plConn, (int)$_SESSION['ss_user_id']);
if (!$plMine['links']) {
    header('Location: index.php');
    exit;
}
$plSections = [['id' => null, 'name' => '']];
foreach ($plMine['groups'] as $g) $plSections[] = $g;

$pageTitleKey = 'self-service.links.title';
$activeNav    = 'links';
$pageStyles = <<<'CSS'
.pl-wrap { width: 100%; max-width: 1100px; box-sizing: border-box; margin: 0 auto; padding: var(--space-6, 24px) var(--space-6, 24px) var(--space-8, 32px); }
.pl-wrap h1 { font-size: var(--font-size-4xl, 24px); font-weight: 600; margin: 0 0 var(--space-2, 8px); color: var(--text, #333); }
.pl-intro { color: var(--text-muted, #666); margin: 0 0 var(--space-5, 20px); font-size: var(--font-size-lg, 14px); }
.pl-search { width: 100%; max-width: 420px; box-sizing: border-box; margin: 0 0 var(--space-5, 20px); padding: var(--space-2, 8px) var(--space-3, 12px);
    border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px); background: var(--surface, #fff); color: var(--text, #333); font-size: var(--font-size-lg, 14px); }
.pl-section { margin-bottom: var(--space-6, 24px); }
.pl-section[hidden] { display: none; }
.pl-section h2 { font-size: var(--font-size-md, 13px); font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: var(--text-muted, #666); margin: 0 0 var(--space-3, 12px); }
.pl-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: var(--space-3, 12px); }
.pl-card { display: flex; align-items: center; gap: var(--space-3, 12px); background: var(--surface, #fff); border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-xl, 10px);
    padding: var(--space-3, 12px) var(--space-4, 16px); text-decoration: none; color: var(--text, #333); transition: transform 0.15s, box-shadow 0.15s; }
.pl-card[hidden] { display: none; }
.pl-card:hover { transform: translateY(-2px); box-shadow: var(--shadow-md, 0 4px 12px rgba(0,0,0,0.08)); }
.pl-tile { flex: 0 0 auto; width: 40px; height: 40px; border-radius: var(--radius-lg, 8px); display: flex; align-items: center; justify-content: center; color: var(--on-accent, #fff); font-weight: 700; font-size: var(--font-size-xl, 16px); }
.pl-tile svg { width: 22px; height: 22px; }
.pl-main { min-width: 0; }
.pl-name { display: block; font-weight: 600; font-size: var(--font-size-lg, 14px); }
.pl-desc { display: block; color: var(--text-muted, #666); font-size: var(--font-size-md, 13px); margin-top: var(--space-1, 4px); }
.pl-none { color: var(--text-muted, #666); padding: var(--space-4, 16px) 0; }
CSS;
require_once __DIR__ . '/includes/header.php';
?>
<div class="pl-wrap">
    <h1><?php echo htmlspecialchars(t('self-service.links.title')); ?></h1>
    <p class="pl-intro"><?php echo htmlspecialchars(t('self-service.links.intro')); ?></p>
    <?php if (count($plMine['links']) > 8): ?>
    <input type="search" class="pl-search" id="plSearch" autocomplete="off" placeholder="<?php echo htmlspecialchars(t('self-service.links.search')); ?>" aria-label="<?php echo htmlspecialchars(t('self-service.links.search')); ?>">
    <?php endif; ?>
    <?php foreach ($plSections as $sec):
        $in = array_values(array_filter($plMine['links'], fn($l) => $l['group_id'] === $sec['id']));
        if (!$in) continue; ?>
    <section class="pl-section">
        <?php if ($sec['name'] !== ''): ?><h2><?php echo htmlspecialchars($sec['name']); ?></h2><?php endif; ?>
        <div class="pl-grid">
            <?php foreach ($in as $l): $g = appLinkGradient($l['colour']); ?>
            <a class="pl-card" href="<?php echo htmlspecialchars($l['url']); ?>" target="_blank" rel="noopener noreferrer"
               data-find="<?php echo htmlspecialchars(mb_strtolower($l['name'] . ' ' . $l['description'] . ' ' . $sec['name'])); ?>">
                <span class="pl-tile" style="background: linear-gradient(135deg, <?php echo htmlspecialchars($g[0]); ?>, <?php echo htmlspecialchars($g[1]); ?>);">
                    <?php if ($l['icon'] !== null): ?>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><?php echo APP_LINK_ICONS[$l['icon']]; ?></svg>
                    <?php else: echo htmlspecialchars(mb_strtoupper(mb_substr(trim($l['name']), 0, 1))); endif; ?>
                </span>
                <span class="pl-main">
                    <span class="pl-name"><?php echo htmlspecialchars($l['name']); ?></span>
                    <?php if ($l['description'] !== ''): ?><span class="pl-desc"><?php echo htmlspecialchars($l['description']); ?></span><?php endif; ?>
                </span>
            </a>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endforeach; ?>
    <div class="pl-none" id="plNone" hidden><?php echo htmlspecialchars(t('self-service.links.no_match')); ?></div>
</div>
<script>
    // Discussion #599: every typed word somewhere in the name, description or group.
    (function () {
        var box = document.getElementById('plSearch');
        if (!box) return;
        box.addEventListener('input', function () {
            var words = box.value.toLowerCase().split(/\s+/).filter(Boolean), any = false;
            document.querySelectorAll('.pl-section').forEach(function (sec) {
                var shown = 0;
                sec.querySelectorAll('.pl-card').forEach(function (a) {
                    var hit = words.every(function (w) { return (a.dataset.find || '').indexOf(w) !== -1; });
                    a.hidden = !hit; if (hit) shown++;
                });
                sec.hidden = !shown; if (shown) any = true;
            });
            document.getElementById('plNone').hidden = any;
        });
    })();
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
