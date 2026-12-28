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
 * Stage 2: My links - the person's own, first, with Add / Edit (api/self-service/my_links.php),
 * when System -> Links lets people keep links of their own. appLinksPortalPage() decides whether
 * the page is open at all.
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
$plPage = appLinksPortalPage($plConn, (int)$_SESSION['ss_user_id']);
if (!$plPage['open']) {
    header('Location: index.php');
    exit;
}
$plMine = ['links' => $plPage['shared'], 'groups' => $plPage['groups']];
$plSections = [['id' => null, 'name' => '']];   // named below, once t() is loaded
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
/* Stage 2: My links - each card with its own Edit button beside it, an Add button on the heading. */
.pl-head { display: flex; align-items: center; justify-content: space-between; gap: var(--space-3, 12px); margin: 0 0 var(--space-3, 12px); }
.pl-head h2 { margin: 0; }
.pl-item { position: relative; }
.pl-item[hidden] { display: none; }
.pl-item .pl-card { padding-right: calc(var(--space-8, 32px) + var(--space-4, 16px)); height: 100%; box-sizing: border-box; }
.pl-edit { position: absolute; top: 50%; right: var(--space-2, 8px); transform: translateY(-50%); background: var(--surface, #fff); border: 1px solid var(--border, #e5e7eb);
    border-radius: var(--radius-md, 6px); padding: var(--space-1, 4px) var(--space-2, 8px); font-size: var(--font-size-sm, 12px); color: var(--text-muted, #666); cursor: pointer; }
.pl-edit:hover { color: var(--text, #333); border-color: var(--text-muted, #666); }
.pl-empty { color: var(--text-muted, #666); font-size: var(--font-size-md, 13px); padding: var(--space-3, 12px) 0; }
.pl-dialog { margin: auto; border: none; border-radius: var(--radius-xl, 10px); padding: 0; width: min(440px, calc(100vw - 32px)); background: var(--surface, #fff); color: var(--text, #333); box-shadow: var(--shadow-2, 0 10px 30px rgba(0,0,0,0.2)); }
.pl-dialog::backdrop { background: rgba(0,0,0,0.45); }
.pl-dialog h3 { margin: 0; padding: var(--space-5, 20px) var(--space-5, 20px) var(--space-2, 8px); font-size: var(--font-size-2xl, 18px); }
.pl-dialog label { display: block; padding: var(--space-2, 8px) var(--space-5, 20px) var(--space-1, 4px); font-size: var(--font-size-md, 13px); font-weight: 600; }
.pl-dialog input[type=text], .pl-dialog input[type=url] { display: block; width: calc(100% - 40px); margin: 0 var(--space-5, 20px); padding: var(--space-2, 8px) var(--space-3, 12px); box-sizing: border-box;
    border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px); background: var(--surface, #fff); color: var(--text, #333); font-size: var(--font-size-lg, 14px); }
.pl-colours { display: flex; flex-wrap: wrap; gap: var(--space-2, 8px); padding: 0 var(--space-5, 20px); }
.pl-colours button { width: 30px; height: 30px; border: 2px solid transparent; border-radius: var(--radius-md, 6px); cursor: pointer; }
.pl-colours button[aria-pressed="true"] { border-color: var(--text, #333); }
.pl-dialog-error { color: var(--danger-text, #b91c1c); padding: var(--space-2, 8px) var(--space-5, 20px) 0; font-size: var(--font-size-md, 13px); }
.pl-dialog-actions { display: flex; justify-content: flex-end; gap: var(--space-2, 8px); padding: var(--space-4, 16px) var(--space-5, 20px) var(--space-5, 20px); }
.pl-dialog-actions .pl-del { margin-right: auto; }
CSS;
require_once __DIR__ . '/includes/header.php';
// After the header: t() is loaded by it. The ungrouped shared links get a heading once My links sit above them.
if ($plPage['can_add'] || $plPage['mine']) $plSections[0]['name'] = t('self-service.links.shared');
$plColours = [];
foreach (array_keys(APP_LINK_COLOURS) as $k) $plColours[] = ['key' => $k, 'gradient' => appLinkGradient($k), 'label' => t('system.links.colour_' . $k)];
?>
<div class="pl-wrap">
    <h1><?php echo htmlspecialchars(t('self-service.links.title')); ?></h1>
    <p class="pl-intro"><?php echo htmlspecialchars(t('self-service.links.intro')); ?></p>
    <?php if ($plPage['can_add'] || $plPage['mine']): /* Stage 2: My links, first */ ?>
    <section class="pl-section pl-mine">
        <div class="pl-head">
            <h2><?php echo htmlspecialchars(t('self-service.links.mine')); ?></h2>
            <?php if ($plPage['can_add']): ?><button type="button" class="btn btn-secondary" id="plAdd"><?php echo htmlspecialchars(t('common.add')); ?></button><?php endif; ?>
        </div>
        <div class="pl-grid" id="plMineGrid"></div>
        <div class="pl-empty" id="plMineEmpty" hidden><?php echo htmlspecialchars(t('self-service.links.mine_none')); ?></div>
    </section>
    <?php endif; ?>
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
<?php if ($plPage['can_add'] || $plPage['mine']): ?>
<dialog class="pl-dialog" id="plDialog" aria-labelledby="plDialogTitle">
    <h3 id="plDialogTitle"></h3>
    <label for="plName"><?php echo htmlspecialchars(t('system.links.name')); ?></label>
    <input type="text" id="plName" maxlength="100" autocomplete="off">
    <label for="plUrl"><?php echo htmlspecialchars(t('system.links.url')); ?></label>
    <input type="url" id="plUrl" maxlength="500" placeholder="https://" autocomplete="off">
    <label><?php echo htmlspecialchars(t('system.links.colour')); ?></label>
    <div class="pl-colours" id="plColours"></div>
    <div class="pl-dialog-error" id="plError" hidden></div>
    <div class="pl-dialog-actions">
        <button type="button" class="btn btn-secondary pl-del" id="plDelete" hidden><?php echo htmlspecialchars(t('common.delete')); ?></button>
        <button type="button" class="btn btn-secondary" id="plCancel"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
        <button type="button" class="btn btn-primary" id="plSave"><?php echo htmlspecialchars(t('common.save')); ?></button>
    </div>
</dialog>
<script>
    // Stage 2: My links on the portal - drawn here, saved through api/self-service/my_links.php.
    (function () {
        var API = '../api/self-service/my_links.php';
        var mine = <?php echo json_encode($plPage['mine'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        var colours = <?php echo json_encode($plColours, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        var L = <?php echo json_encode(['add' => t('self-service.links.mine_add'), 'edit' => t('self-service.links.mine_edit'), 'edit_button' => t('common.edit'),
                                        'failed' => t('system.links.save_failed'), 'confirm' => t('self-service.links.mine_delete_confirm')], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        var $ = function (id) { return document.getElementById(id); };
        var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
        var grad = function (k) { var c = (colours.filter(function (x) { return x.key === k; })[0] || colours[colours.length - 1]).gradient; return 'linear-gradient(135deg, ' + c[0] + ', ' + c[1] + ')'; };
        var editing = null, colour = 'blue';

        function draw() {
            $('plMineGrid').innerHTML = mine.map(function (l, i) {
                return '<div class="pl-item" data-find="' + esc(l.name.toLowerCase()) + '"><a class="pl-card" href="' + esc(l.url) + '" target="_blank" rel="noopener noreferrer">'
                    + '<span class="pl-tile" style="background:' + esc(grad(l.colour)) + '">' + esc(l.name.trim().charAt(0).toUpperCase()) + '</span>'
                    + '<span class="pl-main"><span class="pl-name">' + esc(l.name) + '</span></span></a>'
                    + '<button type="button" class="pl-edit" data-i="' + i + '">' + esc(L.edit_button) + '</button></div>';
            }).join('');
            $('plMineEmpty').hidden = mine.length > 0;
            Array.prototype.forEach.call(document.querySelectorAll('.pl-edit'), function (b) { b.onclick = function () { open(mine[+b.dataset.i]); }; });
        }
        function pick() {
            $('plColours').innerHTML = colours.map(function (c) {
                return '<button type="button" data-c="' + c.key + '" aria-pressed="' + (c.key === colour) + '" title="' + esc(c.label) + '" aria-label="' + esc(c.label) + '" style="background:' + esc(grad(c.key)) + '"></button>';
            }).join('');
            Array.prototype.forEach.call($('plColours').querySelectorAll('[data-c]'), function (b) { b.onclick = function () { colour = b.dataset.c; pick(); }; });
        }
        function open(l) {
            editing = l || null;
            colour = l ? l.colour : 'blue';
            $('plDialogTitle').textContent = l ? L.edit : L.add;
            $('plName').value = l ? l.name : '';
            $('plUrl').value = l ? l.url : '';
            $('plDelete').hidden = !l;
            $('plError').hidden = true;
            pick();
            $('plDialog').showModal();
        }
        function send(body) {
            return fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
                .then(function (r) { return r.json(); })
                .then(function (r) { if (!r.success) throw new Error(r.error || L.failed); mine = r.mine; draw(); $('plDialog').close(); })
                .catch(function (e) { $('plError').textContent = e.message; $('plError').hidden = false; });
        }
        $('plSave').onclick = function () { send({ action: 'save', id: editing ? editing.id : 0, name: $('plName').value, url: $('plUrl').value.trim(), colour: colour }); };
        $('plDelete').onclick = function () { if (editing && confirm(L.confirm.replace('{name}', editing.name))) send({ action: 'delete', id: editing.id }); };
        $('plCancel').onclick = function () { $('plDialog').close(); };
        if ($('plAdd')) $('plAdd').onclick = function () { open(null); };
        draw();
    })();
</script>
<?php endif; ?>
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
