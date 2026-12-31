<?php
/**
 * Logistics - help (#554). The house help-page style (help.css, wiki Help-Page-House-Style),
 * in the module's accent, on the pattern of purchase-orders/help.php. Every word is in
 * lang/<locale>/logistics.php under help.*.
 *
 * Rewritten 22 Dec 2026: the first version was a plain card of five paragraphs, not the house
 * style. One job per section, the screen's own words, data-cap on the sections that need a
 * permission - the help assistant answers from these sections.
 *
 * HOW A SECTION IS DRAWN: from the ENGLISH array help.<section>, key by key in order, the key's
 * prefix choosing the block (the text itself comes through t(), so a locale's translation is
 * used and English fills any gap):
 *   title, lead      the heading and its standfirst
 *   p1, p2...        a paragraph          note1...   a callout (.help-note)
 *   s1, s2...        numbered steps       u1...      a bulleted list
 *   d1t + d1d...     term and description (.help-defs)
 *   c1t + c1b...     cards (.help-cards)  h_*        a sub-heading
 *   f1, f2...        the main flow (.help-flow)       l1a, l1b...   a loop, one flow per number
 * Adding a paragraph is adding a key in lang/en - no markup to touch.
 *
 * TRAP: text is escaped, then only <strong>, <em> and <code> are let back in (helpRich()) -
 * never echo a help string raw.
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/i18n.php';
require_once '../includes/timezone.php';
require_once '../includes/theme.php';
I18n::initFromSession();
Tz::init();

requireModuleAccess('logistics');

$current_page = 'help';
$path_prefix = '../';
$translationNamespaces = ['common', 'logistics'];

// The page: groups of sections, in order; the permission a section describes (data-cap).
$groups = [
    'start'  => ['overview' => null, 'first_steps' => 'logistics.manage', 'perms' => null],
    'ship'   => ['create' => 'logistics.ship', 'ends' => 'logistics.ship', 'handover' => 'logistics.ship', 'assets' => 'logistics.ship',
                 'links' => 'logistics.ship', 'moving' => 'logistics.ship', 'lock' => null, 'dashboard' => null, 'finding' => null, 'quick_track' => null, 'history' => null],
    'arrive' => ['receiving' => 'logistics.ship', 'ack' => 'logistics.ship', 'closing' => 'logistics.ship', 'cancel' => 'logistics.ship'],
    'setup'  => ['services' => 'logistics.services', 'purposes_setup' => 'logistics.purposes', 'states_setup' => 'logistics.states'],
    'more'   => ['in_assets' => null, 'reports' => null, 'workflows' => null, 'ask_ai' => null, 'trouble' => null],
];
$en = (require '../lang/en/logistics.php')['help'];

/** A help string, escaped, with only <strong>, <em> and <code> let back in. */
function helpRich(string $key): string
{
    $s = htmlspecialchars(t('logistics.help.' . $key));
    return preg_replace('#&lt;(/?)(strong|em|code)&gt;#', '<$1$2>', $s);
}

/** One section's body, drawn from the order and prefixes of its English keys (see the header). */
function helpBody(string $id, array $keys): string
{
    $out = ''; $run = null; $buf = [];
    $flush = function () use (&$run, &$buf, &$out, $id) {
        if (!$buf) return;
        $k = fn($x) => $id . '.' . $x;
        switch ($run) {
            case 's':
                $out .= '<div class="help-steps">';
                foreach ($buf as $i => $x) $out .= '<div class="help-step"><div class="help-step-num">' . ($i + 1) . '</div><div>' . helpRich($k($x)) . '</div></div>';
                $out .= '</div>';
                break;
            case 'u':
                $out .= '<ul>' . implode('', array_map(fn($x) => '<li>' . helpRich($k($x)) . '</li>', $buf)) . '</ul>';
                break;
            case 'd':
                $out .= '<div class="help-defs">' . implode('', array_map(fn($x) => '<div class="help-def"><div class="help-def-term">' . helpRich($k($x . 't'))
                    . '</div><div class="help-def-desc">' . helpRich($k($x . 'd')) . '</div></div>', $buf)) . '</div>';
                break;
            case 'c':
                // TRAP: the body is a <span>, not a <p> - help.css makes the first <strong> in a card a block title unless it is inside a span.
                $out .= '<div class="help-cards">' . implode('', array_map(fn($x) => '<div class="help-card"><h4>' . helpRich($k($x . 't'))
                    . '</h4><span>' . helpRich($k($x . 'b')) . '</span></div>', $buf)) . '</div>';
                break;
            case 'f':
                // The usual journey; In transit (f3), where the lock starts, is the one marked.
                $out .= '<div class="help-flow">' . implode('<div class="help-flow-arrow">&rarr;</div>', array_map(fn($x) => '<div class="help-flow-step'
                    . ($x === 'f3' ? ' accent' : '') . '">' . helpRich($k($x)) . '</div>', $buf)) . '</div>';
                break;
            default:   // a loop: l1a, l1b... - one flow
                $out .= '<div class="help-flow">' . implode('<div class="help-flow-arrow">&rarr;</div>', array_map(fn($x) => '<div class="help-flow-step">'
                    . helpRich($k($x)) . '</div>', $buf)) . '</div>';
        }
        $buf = []; $run = null;
    };
    foreach ($keys as $key) {
        if ($key === 'title' || $key === 'lead') continue;
        if (preg_match('/^d(\d+)d$/', $key) || preg_match('/^c(\d+)b$/', $key)) continue;   // the second half of a pair
        if (preg_match('/^s\d+$/', $key))            $type = 's';
        elseif (preg_match('/^u\d+$/', $key))        $type = 'u';
        elseif (preg_match('/^f\d+$/', $key))        $type = 'f';
        elseif (preg_match('/^d(\d+)t$/', $key))     { $type = 'd'; $key = substr($key, 0, -1); }
        elseif (preg_match('/^c(\d+)t$/', $key))     { $type = 'c'; $key = substr($key, 0, -1); }
        elseif (preg_match('/^l(\d+)[a-z]$/', $key, $m)) $type = 'l' . $m[1];
        else $type = '';
        if ($type !== $run) $flush();
        if ($type === '') {
            if (strpos($key, 'note') === 0) $out .= '<p class="help-note">' . helpRich($id . '.' . $key) . '</p>';
            elseif (strpos($key, 'h_') === 0) $out .= '<h4>' . helpRich($id . '.' . $key) . '</h4>';
            else $out .= '<p>' . helpRich($id . '.' . $key) . '</p>';
            continue;
        }
        $run = $type; $buf[] = $key;
    }
    $flush();
    return $out;
}
?>

<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo BASE_URL; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('logistics', t('logistics.nav.help'))); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/help.css?v=6">
    <style>
        /* The only thing a help page should need to say for itself: its colour. */
        body {
            --accent:       var(--lgx-accent, #334e68);
            --accent-hover: var(--lgx-accent-hover, #243b53);
            --accent-soft:  var(--lgx-accent-soft, #e6edf4);
            --on-accent:    var(--lgx-on-accent, #fff);
        }
    </style>
    <link rel="stylesheet" href="../assets/css/mobile.css?v=222">
</head>
<body data-mobile-module="logistics" data-mobile-page="logistics-help">
    <?php include 'includes/header.php'; ?>

    <div class="help-container">
        <div class="help-sidebar">
            <?php $n = 0; foreach ($groups as $g => $sections): ?>
            <h3><?php echo helpRich('groups.' . $g); ?></h3>
            <?php foreach ($sections as $id => $cap): $n++; ?>
            <a href="#<?php echo $id; ?>" class="help-nav-link<?php echo $n === 1 ? ' active' : ''; ?>" data-section="<?php echo $id; ?>">
                <span class="help-nav-num"><?php echo $n; ?></span>
                <?php echo helpRich($id . '.title'); ?>
            </a>
            <?php endforeach; endforeach; ?>
        </div>

        <div class="help-main" id="helpMain">
            <div class="help-hero">
                <h2><?php echo helpRich('intro_title'); ?></h2>
                <p><?php echo helpRich('intro_body'); ?></p>
            </div>
            <div class="help-content">
                <?php $n = 0; foreach ($groups as $g => $sections): foreach ($sections as $id => $cap): $n++; ?>
                <div class="help-section" id="<?php echo $id; ?>"<?php echo $cap ? ' data-cap="' . htmlspecialchars($cap) . '"' : ''; ?>>
                    <div class="help-section-header">
                        <span class="help-section-num"><?php echo $n; ?></span>
                        <div><h3><?php echo helpRich($id . '.title'); ?></h3><p><?php echo helpRich($id . '.lead'); ?></p></div>
                    </div>
                    <?php echo helpBody($id, array_keys($en[$id] ?? [])); ?>
                </div>
                <?php endforeach; endforeach; ?>
            </div>
        </div>
    </div>

    <script>
        // Scroll-spy: highlight the section in view (the house help-page script).
        const helpMain = document.getElementById('helpMain');
        const navLinks = document.querySelectorAll('.help-nav-link');
        const sections = [];
        navLinks.forEach(link => {
            const el = document.getElementById(link.dataset.section);
            if (el) sections.push({ id: link.dataset.section, el });
        });
        helpMain.addEventListener('scroll', function () {
            const scrollTop = helpMain.scrollTop;
            let current = sections[0] ? sections[0].id : null;
            for (const s of sections) if (s.el.offsetTop - 200 <= scrollTop) current = s.id;
            navLinks.forEach(link => link.classList.toggle('active', link.dataset.section === current));
        });
        navLinks.forEach(link => link.addEventListener('click', function (e) {
            e.preventDefault();
            const el = document.getElementById(this.dataset.section);
            if (el) helpMain.scrollTo({ top: helpMain.scrollTop + (el.getBoundingClientRect().top - helpMain.getBoundingClientRect().top) - 20, behavior: 'smooth' });
        }));
    </script>
    <script src="../assets/js/mobile.js?v=106"></script>
</body>
</html>
