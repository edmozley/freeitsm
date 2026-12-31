<?php
/**
 * Purchase orders - help (7.0.0, discussion #559). The house help-page style (help.css,
 * wiki Help-Page-House-Style), in the module's accent. Every word is in
 * lang/<locale>/purchase-orders.php under help.*.
 *
 * Rewritten 19 Dec 2026 for the help assistant (wiki Help-Page-House-Style §8): one job per
 * section, the way there written out, the screen's own words, data-cap on the sections an
 * administrator does - because the assistant answers from these sections, the more each one
 * says the better its answers.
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

requireModuleAccess('purchase-orders');

$current_page = 'help';
$path_prefix = '../';
$translationNamespaces = ['common', 'purchase-orders'];

// The page: groups of sections, in order; the permission an admin section describes (data-cap).
$groups = [
    'start'     => ['overview' => null, 'lifecycle' => null, 'setup' => 'purchase_orders.manage', 'perms' => null],
    'daily'     => ['dashboard' => null, 'finding' => null, 'register' => 'purchase_orders.register', 'party' => null, 'organisations' => null, 'lines' => 'purchase_orders.general',
                    'numbering' => 'purchase_orders.numbering', 'statuses' => 'purchase_orders.statuses', 'overdue' => null, 'documents' => null,
                    'links' => null, 'history' => null, 'delete' => 'purchase_orders.delete'],
    'approvals' => ['chains' => 'purchase_orders.approvals', 'which_chain' => 'purchase_orders.approvals', 'send_approval' => 'purchase_orders.register',
                    'approving' => null, 'portal_approvers' => null, 'waiting' => null, 'stuck' => null, 'withdraw' => 'purchase_orders.register', 'record' => null],
    'money'     => ['tax' => 'purchase_orders.tax', 'budgets' => 'purchase_orders.budgets', 'budget_po' => null, 'budget_settings' => 'purchase_orders.budget_settings',
                    'ordering' => null, 'sending' => 'purchase_orders.register', 'assets_stock' => null, 'received' => null, 'companies' => null],
    'assistant' => ['ai_setup' => 'purchase_orders.ai', 'fill' => 'purchase_orders.register', 'askai' => null, 'draft' => 'purchase_orders.register'],
    'connected' => ['elsewhere' => null, 'calendar' => 'purchase_orders.general', 'workflows' => null, 'reports' => null, 'ask_talk' => null, 'rest' => null,
                    'settings' => 'purchase_orders.manage', 'trouble' => null],
];
$en = (require '../lang/en/purchase-orders.php')['help'];

/** A help string, escaped, with only <strong>, <em> and <code> let back in. */
function helpRich(string $key): string
{
    $s = htmlspecialchars(t('purchase-orders.help.' . $key));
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
                // The main path; the approval stage (f3) is the one marked.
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
    <title><?php echo htmlspecialchars(pageTitle('purchase-orders', t('purchase-orders.nav.help'))); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/help.css?v=6">
    <link rel="stylesheet" href="../assets/css/purchase-orders.css?v=32">
    <link rel="stylesheet" href="../assets/css/mobile.css?v=216">
</head>
<body data-mobile-module="purchase-orders" data-mobile-page="purchase-orders-help">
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
    <script src="../assets/js/mobile.js?v=100"></script>
</body>
</html>
