<?php
/**
 * Global Search - help for analysts (the results page's Help button).
 *
 * Prose, in English, as the System help pages are. Shown only while Global
 * Search is switched on; the administrators' side (switching it on, rebuilding)
 * is in System → Search → Help (system/help/search.php#global-admin).
 */
session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/i18n.php';
require_once __DIR__ . '/../includes/theme.php';
require_once __DIR__ . '/../includes/timezone.php';
require_once __DIR__ . '/../includes/search/global.php';
I18n::initFromSession();
Tz::init();
if (!isset($_SESSION['analyst_id'])) {
    header('Location: ' . BASE_URL . 'auth/login.php');
    exit;
}
$conn = connectToDatabase();
if (!globalSearchAvailableFor($conn, (int)$_SESSION['analyst_id'])) {
    header('Location: ' . BASE_URL);
    exit;
}
$multi = isMultiTenant($conn);
$current_page = 'help';
$path_prefix = '../';
$translationNamespaces = ['common', 'search'];
$sections = ['overview' => 'What it searches', 'keywords' => 'Narrowing a search', 'results' => 'Reading the results',
             'palette' => 'Search and Ctrl-K', 'nothing' => 'When nothing turns up'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo BASE_URL; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(t('search.title') . ' - ' . t('search.help')); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <link rel="stylesheet" href="../assets/css/help.css?v=6">
    <style>
        body { --accent: var(--gs-accent, #455a64); --accent-hover: var(--gs-accent-hover, #37474f); --accent-soft: var(--gs-accent-soft, #eceff1); --on-accent: var(--gs-on-accent, #fff); }
    </style>
    <link rel="stylesheet" href="../assets/css/mobile.css?v=219">
</head>
<body>
    <?php include __DIR__ . '/includes/header.php'; ?>

    <div class="help-container">
        <div class="help-sidebar">
            <h3>Guide</h3>
            <?php $n = 0; foreach ($sections as $id => $label): $n++; ?>
            <a href="#<?php echo $id; ?>" class="help-nav-link<?php echo $n === 1 ? ' active' : ''; ?>" data-section="<?php echo $id; ?>">
                <span class="help-nav-num"><?php echo $n; ?></span> <?php echo htmlspecialchars($label); ?>
            </a>
            <?php endforeach; ?>
        </div>

        <div class="help-main" id="helpMain">
            <div class="help-hero">
                <h2>Global Search</h2>
                <p>Find where a word appears anywhere in FreeITSM, when you do not know which module or record it is in.</p>
            </div>
            <div class="help-content">

                <div class="help-section" id="overview">
                    <div class="help-section-header"><span class="help-section-num">1</span>
                        <div><h3>What it searches</h3>
                        <p>One search across the text of records, not just their names or numbers.</p></div>
                    </div>
                    <div class="help-table"><table>
                        <thead><tr><th>Module</th><th>What is searched</th></tr></thead>
                        <tbody>
                            <tr><td><strong>Tickets</strong></td><td>the subject, every message, notes, and the text of attachments</td></tr>
                            <tr><td><strong>Tasks</strong></td><td>the title and description</td></tr>
                            <tr><td><strong>Changes</strong></td><td>the title, description, reason, risk, test and rollback plans, and the review</td></tr>
                            <tr><td><strong>Problems</strong></td><td>the title, description, root cause and workaround</td></tr>
                            <tr><td><strong>Contracts</strong></td><td>the title and description</td></tr>
                            <tr><td><strong>Projects</strong></td><td>the name, summary, goal, business case, benefits, approval and health notes</td></tr>
                            <tr><td><strong>Knowledge</strong></td><td>articles, drafts included, archived ones not</td></tr>
                            <tr><td><strong>Documents</strong></td><td>the text inside documents attached to records</td></tr>
                        </tbody>
                    </table></div>
                    <p>You only ever see what you could open anyway: modules you have access to<?php if ($multi): ?>, in every company you have access to - not just the one you are working in<?php endif; ?>. Members-only projects stay hidden unless you are on the team.</p>
                    <div class="help-note">Comments and history on tasks, changes, problems and projects are not searched yet - only the record's own text and its attached documents.</div>
                </div>

                <div class="help-section" id="keywords">
                    <div class="help-section-header"><span class="help-section-num">2</span>
                        <div><h3>Narrowing a search</h3>
                        <p>Type these anywhere in the box. Typing one opens a picker so you do not have to remember the exact spelling.</p></div>
                    </div>
                    <div class="help-table"><table>
                        <thead><tr><th>Type</th><th>To</th><th>Example</th></tr></thead>
                        <tbody>
                            <tr><td><code>in:</code></td><td>search one module (repeat it for several)</td><td><code>in:tasks invoice</code></td></tr>
                            <tr><td><code>after:</code></td><td>records created on or after a day</td><td><code>after:2026-01-01</code></td></tr>
                            <tr><td><code>before:</code></td><td>records created on or before a day</td><td><code>before:2026-03-31</code></td></tr>
                            <?php if ($multi): ?><tr><td><code>company:</code></td><td>one company (every company of that name, if two share it)</td><td><code>company:"Acme Ltd"</code></td></tr><?php endif; ?>
                            <tr><td><code>"…"</code></td><td>an exact phrase</td><td><code>"credit note"</code></td></tr>
                            <tr><td><code>-word</code></td><td>leave out records with that word</td><td><code>invoice -draft</code></td></tr>
                        </tbody>
                    </table></div>
                    <p>The date is when the <em>record</em> was created. A ticket counts by the day it was opened, even if the word is in a reply from months later, so one ticket is never split across a date range.</p>
                </div>

                <div class="help-section" id="results">
                    <div class="help-section-header"><span class="help-section-num">3</span>
                        <div><h3>Reading the results</h3>
                        <p>Grouped by module, the module with the strongest match first.</p></div>
                    </div>
                    <p>Each record shows an icon for its kind (ticket, task, knowledge article and so on), its status and - for a ticket - its department. Each group shows its best three records and how many there are; <strong>See all</strong> opens the full list for that module, twenty at a time (<strong>More</strong> loads the next twenty). When many modules match, the two strongest are shown and one button shows the rest.</p>
                    <p><strong>Sort</strong>, above the results, is <strong>Best match</strong> or <strong>Newest first</strong> (by the day each record was created). The search finds the same records either way.</p>
                    <h4>Two layouts</h4>
                    <p>The two buttons beside the search box choose how the page looks. Your choice is remembered for you only; nobody else's page changes.</p>
                    <ul>
                        <li><strong>List</strong> (the first button, and the default) - a tab for each module with its count, a date dropdown<?php if ($multi): ?> and a company dropdown<?php endif; ?> on the right, and the results in one column.</li>
                        <li><strong>Filters and preview</strong> (the second button) - ticks for the modules, the date choices<?php if ($multi): ?> and the company<?php endif; ?> on the left, the results in the middle, and the result you pick shown on the right with <strong>Open</strong> and <strong>Copy</strong> (a link to it). <strong>↑</strong> and <strong>↓</strong> move through the results and <strong>Enter</strong> opens one. It needs a wide window: on a narrower one, and on a phone, the page shows the list instead.</li>
                    </ul>
                    <p>The tabs, ticks and dropdowns only write keywords into the box (<code>in:</code>, <code>after:</code><?php if ($multi): ?>, <code>company:</code><?php endif; ?>), so whatever you pick can be read, changed or bookmarked there. <strong>Last 30 days</strong> and <strong>Last 12 months</strong> count back from today; <strong>Custom range…</strong> opens the date picker.</p>
                    <p>A ticket appears once, however many of its messages matched. The highlighted words are what was searched for; a match marked <strong>Internal note</strong> was found in a note your requesters cannot see.</p>
                    <p>The <strong>ⓘ</strong> beside a result shows a short preview - for a ticket its status and who it is with, for a project its status, health and owner, for a document its type, size and the records it is attached to - without leaving the page. It shows only what opening the record would.</p>
                    <div class="help-note">The address of the page holds the whole search, so you can bookmark it, send it to a colleague, or use Back to return to the previous search.</div>
                </div>

                <div class="help-section" id="palette">
                    <div class="help-section-header"><span class="help-section-num">4</span>
                        <div><h3>Search and Ctrl-K</h3>
                        <p>Two tools for two jobs.</p></div>
                    </div>
                    <p><strong>Ctrl-K</strong> (⌘K on a Mac) jumps to a thing you can name - a ticket number, an asset, a person - and works on every page. Its last row, <strong>See all results</strong>, opens this page for what you typed. If your administrator has turned it on, the home page also has a search box that opens this page.</p>
                    <p>The two can show different numbers: Ctrl-K looks at names in the company you are working in, while this page searches the text of records<?php if ($multi): ?> in every company you can access<?php endif; ?>. Assets, configuration items, people and suppliers are found by Ctrl-K, not here.</p>
                </div>

                <div class="help-section" id="nothing">
                    <div class="help-section-header"><span class="help-section-num">5</span>
                        <div><h3>When nothing turns up</h3>
                        <p>Search matches whole words and words that start with what you typed: <em>printer</em> finds <em>printers</em>, but a typo finds nothing and <em>printing</em> does not find <em>printer</em>.</p></div>
                    </div>
                    <ul>
                        <li><strong>"… is too short to search"</strong> - the database ignores very short words (often anything under three letters). Use a longer word with it.</li>
                        <li><strong>Filters only</strong> - <code>in:</code>, <code>after:</code> and the rest narrow a search but do not search on their own; add at least one word.</li>
                        <li><strong>A record you know exists</strong> - check the filters in the chips, then try fewer words. If records created before Global Search was switched on are missing, an administrator needs to rebuild the index in System → Search.</li>
                        <li><strong>Documents</strong> are found through the records they are attached to: you see a document when you can open at least one of them<?php if ($multi): ?>, in any company you have access to<?php endif; ?>.</li>
                    </ul>
                </div>

            </div>
        </div>
    </div>

    <script>
        // Scroll-spy, as the other help guides.
        const helpMain = document.getElementById('helpMain');
        const navLinks = document.querySelectorAll('.help-nav-link');
        const sections = [];
        navLinks.forEach(link => {
            const el = document.getElementById(link.dataset.section);
            if (el) sections.push({ id: link.dataset.section, el: el });
        });
        helpMain.addEventListener('scroll', function () {
            const scrollTop = helpMain.scrollTop;
            let current = sections[0] && sections[0].id;
            for (const s of sections) if (s.el.offsetTop - 200 <= scrollTop) current = s.id;
            navLinks.forEach(link => link.classList.toggle('active', link.dataset.section === current));
        });
        navLinks.forEach(link => {
            link.addEventListener('click', function (e) {
                e.preventDefault();
                const el = document.getElementById(this.dataset.section);
                if (el) {
                    const containerTop = helpMain.getBoundingClientRect().top;
                    helpMain.scrollTo({ top: helpMain.scrollTop + (el.getBoundingClientRect().top - containerTop) - 20, behavior: 'smooth' });
                }
                navLinks.forEach(l => l.classList.remove('active'));
                this.classList.add('active');
            });
        });
    </script>
    <script src="../assets/js/mobile.js?v=103"></script>
</body>
</html>
