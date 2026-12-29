<?php
/**
 * The portal designer's page model (wiki Portal-Designer-Design, GH #604) - stage 1.
 *
 * A DESIGN is the portal home page for one company, or the default (tenant 0) for
 * everyone whose company has none. It has a LOOK (a style preset: 'classic' or
 * 'cards'), and a list of SECTIONS; a section has a column LAYOUT from a fixed set,
 * and each column holds WIDGETS, top to bottom.
 *
 *   design = ['tenant_id' => 0, 'look' => 'cards', 'template' => 'cards', 'stored' => false,
 *             'sections' => [ ['layout' => 'two_one', 'columns' => [ [widget, ...], [widget, ...] ]], ... ]]
 *   widget = ['widget' => 'tickets', 'title' => '', 'options' => ['limit' => 6, ...]]
 *
 * Where a design comes from, in order (portalDesignFor):
 *   1. the person's company's stored design;
 *   2. the stored default design (tenant 0);
 *   3. a TEMPLATE, built in code from today's settings - System -> Self-service portal ->
 *      Appearance -> Home page layout (Classic / Cards) and the Cards button settings.
 * So an install that has never stored a design renders exactly what it rendered before.
 *
 * TRAP: a widget appears AT MOST ONCE in a design. The page's script finds each
 * widget's containers by id (getElementById finds only the first), so a second copy
 * would be drawn and never filled. portalDesignValidate() refuses it, and the page
 * skips a repeat that somehow got stored.
 *
 * TRAP: which design a person sees comes from THEIR company (users.tenant_id), worked
 * out on the server - never from a request parameter - so nobody can see another
 * company's design (departments and companies are access).
 */

require_once __DIR__ . '/self_service_settings.php';

/** Column layouts: key => the width of each column, left to right. */
const PORTAL_DESIGN_LAYOUTS = [
    'one'     => ['full'],
    'halves'  => ['half', 'half'],
    'two_one' => ['two_thirds', 'one_third'],
    'one_two' => ['one_third', 'two_thirds'],
    'thirds'  => ['one_third', 'one_third', 'one_third'],
];

/** Looks (style presets). Stage 3 adds the separate style settings on top. */
const PORTAL_DESIGN_LOOKS = ['classic', 'cards'];

/** Templates you can start a design from. Classic is kept for ever (Ed, 25 Dec 2026). */
const PORTAL_DESIGN_TEMPLATES = ['classic', 'cards'];

/**
 * The style (stage 3): every option and its choices. The FIRST choice of each is
 * the default and means "as the look draws it" - a design that leaves them all at
 * the default draws exactly what it drew before stage 3 (Classic: 7.8.0's page).
 * Each other choice becomes a body class, pds-<option>-<choice>, styled in
 * assets/css/portal-styles.css on EVERY portal page, not only the home page.
 * Ed, 25 Dec 2026: "get super creative" - colours, header, background, cards,
 * corners, shadows, spacing, fonts, buttons, tables, badges, footer, width.
 * TRAP: choices are fixed lists (no typed config); the only typed values are the
 * custom accent colour (a #rrggbb picked from a colour picker) and the footer text.
 */
const PORTAL_DESIGN_STYLE = [
    'scheme'      => ['portal', 'ocean', 'forest', 'sunset', 'berry', 'violet', 'slate', 'graphite', 'custom'],
    'header'      => ['standard', 'gradient', 'glass', 'light'],
    'header_size' => ['standard', 'compact', 'tall'],
    'nav'         => ['look', 'pills', 'underline', 'plain'],
    'background'  => ['plain', 'wash', 'mesh', 'dusk'],
    'cards'       => ['look', 'flat', 'outlined', 'raised', 'glass', 'tinted'],
    'corners'     => ['look', 'sharp', 'soft', 'rounded', 'round'],
    'shadows'     => ['look', 'none', 'subtle', 'soft', 'floating'],
    'spacing'     => ['look', 'compact', 'roomy'],
    'font'        => ['standard', 'modern', 'friendly', 'rounded', 'classic', 'elegant'],
    'text'        => ['standard', 'smaller', 'larger'],
    'headings'    => ['standard', 'light', 'bold', 'heavy'],
    'buttons'     => ['look', 'square', 'rounded', 'pill'],
    'button_fill' => ['look', 'filled', 'outline', 'soft'],
    'button_size' => ['standard', 'small', 'large'],
    'tables'      => ['look', 'lined', 'striped', 'plain', 'boxed'],
    'badges'      => ['look', 'solid', 'outline', 'square'],
    'width'       => ['full', '1200', '1400', '1600'],
    'footer'      => ['none', 'plain', 'sticky'],
];

/**
 * The portal menu's items (the keys of $portalNav in self-service/includes/header.php),
 * in order. A design can give each its own name and hide it (Ed, 25 Dec 2026:
 * "different organisations will use different terminology").
 * TRAP: hiding takes an item off the MENU only - it is not a permission. Every page
 * still asks who may open it, as it always has; and an item the person may not use
 * (a manager's tab, a switched-off module) stays hidden whatever the design says.
 * The home page cannot be hidden.
 */
const PORTAL_DESIGN_MENU = ['dashboard', 'tickets', 'team_tickets', 'approvals', 'help_centre', 'news', 'training', 'equipment',
                            'my_access', 'services_i_own', 'org_chart', 'starters', 'ai', 'maps', 'links', 'help'];   // maps: discussion #503; links: discussion #599

/** A menu with every item present: ['key' => ['label' => '', 'hidden' => false], ...]. */
function portalDesignMenu($menu): array
{
    $menu = is_array($menu) ? $menu : [];
    $out = [];
    foreach (PORTAL_DESIGN_MENU as $k) {
        $label = (string)($menu[$k]['label'] ?? '');
        $out[$k] = [
            'label'  => preg_match('/^[^\x00-\x1F\x7F]{0,40}$/u', $label) ? trim($label) : '',
            'hidden' => $k !== 'dashboard' && !empty($menu[$k]['hidden']),
        ];
    }
    return $out;
}

/** True when a menu changes nothing (every name empty, nothing hidden) - stored as NULL. */
function portalDesignMenuIsDefault(array $menu): bool
{
    foreach (portalDesignMenu($menu) as $item) {
        if ($item['label'] !== '' || $item['hidden']) return false;
    }
    return true;
}

/** A style with every option present: unknown or missing choices become the default. */
function portalDesignStyle($style): array
{
    $style = is_array($style) ? $style : [];
    $out = [];
    foreach (PORTAL_DESIGN_STYLE as $k => $choices) {
        $out[$k] = in_array($style[$k] ?? null, $choices, true) ? $style[$k] : $choices[0];
    }
    $accent = (string)($style['accent'] ?? '');
    $out['accent'] = preg_match('/^#[0-9a-fA-F]{6}$/', $accent) ? strtolower($accent) : '';
    $text = (string)($style['footer_text'] ?? '');
    $out['footer_text'] = preg_match('/^[^\x00-\x1F\x7F]{0,200}$/u', $text) ? $text : '';
    return $out;
}

/** The body classes for a style: one per option that is not its default. */
function portalDesignStyleClasses(array $style): array
{
    $style = portalDesignStyle($style);
    $classes = [];
    foreach (PORTAL_DESIGN_STYLE as $k => $choices) {
        if ($style[$k] !== $choices[0]) $classes[] = 'pds-' . str_replace('_', '-', $k) . '-' . $style[$k];
    }
    // A custom scheme with no colour chosen draws as the portal's own colours.
    if ($style['scheme'] === 'custom' && $style['accent'] === '') $classes = array_values(array_diff($classes, ['pds-scheme-custom']));
    // One class for "a scheme is in use", so the header rule is written once.
    if (preg_grep('/^pds-scheme-/', $classes)) $classes[] = 'pds-schemed';
    return $classes;
}

/**
 * The CSS custom properties a custom accent needs: the colour, and the ink on it -
 * dark or white, whichever reads better (relative luminance, WCAG). The dark theme
 * lightens the accent in CSS and always uses dark ink on it.
 */
function portalDesignStyleVars(array $style): string
{
    $style = portalDesignStyle($style);
    if ($style['scheme'] !== 'custom' || $style['accent'] === '') return '';
    $hex = substr($style['accent'], 1);
    $lin = function (int $c): float { $c /= 255; return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4; };
    $l = 0.2126 * $lin(hexdec(substr($hex, 0, 2))) + 0.7152 * $lin(hexdec(substr($hex, 2, 2))) + 0.0722 * $lin(hexdec(substr($hex, 4, 2)));
    // White ink when it contrasts better than near-black (#111: luminance about 0.0056).
    $ink = (1.05 / ($l + 0.05)) >= (($l + 0.05) / 0.0556) ? '#ffffff' : '#111111';
    return '--pds-accent:' . $style['accent'] . ';--pds-ink:' . $ink . ';';
}

/**
 * Every widget: the widths it can be drawn at, the portal module it needs (null =
 * always available), and its options with their defaults. A widget is never
 * offered for a column it does not fit.
 */
function portalDesignWidgets(): array
{
    return [
        // GH #645: tagline - the line under the greeting, empty = the translated default. The heading
        // (title) still replaces the greeting itself, so a personal greeting can keep your own line.
        'welcome'   => ['widths' => ['full', 'two_thirds', 'half'],              'module' => null,             'options' => ['tagline' => '']],
        'actions'   => ['widths' => ['full', 'two_thirds', 'half', 'one_third'], 'module' => null,
                        // Empty labels = the translated default for the look; primary: which button is filled.
                        'options' => ['service_label' => '', 'help_label' => '', 'primary' => 'none']],
        'approvals' => ['widths' => ['full', 'two_thirds', 'half'],              'module' => null,             'options' => []],
        // GH #645: half too - its cards wrap to one column (240px minimum each), so it stays readable.
        'training'  => ['widths' => ['full', 'two_thirds', 'half'],              'module' => 'lms',            'options' => []],
        // display: 'bars' (the coloured edge, as always) or 'tiles' (a label, the number and a
        // line under it - #604's mockup); captions: your own line per status id, empty = worked out.
        'counts'    => ['widths' => ['full', 'two_thirds'],                      'module' => null,             'options' => ['display' => 'bars', 'captions' => []]],
        'overview'  => ['widths' => ['two_thirds', 'half', 'one_third'],         'module' => null,             'options' => []],
        // limit 0 = everything the API returns (ten); show_more adds the link / button.
        'tickets'   => ['widths' => ['full', 'two_thirds'],                      'module' => null,             'options' => ['limit' => 0, 'show_more' => false]],
        'requests'  => ['widths' => ['full', 'two_thirds'],                      'module' => 'forms',          'options' => ['limit' => 0, 'show_more' => false]],
        'status'    => ['widths' => ['full', 'two_thirds', 'half', 'one_third'], 'module' => 'service-status', 'options' => []],
        'articles'  => ['widths' => ['full', 'two_thirds', 'half', 'one_third'], 'module' => 'knowledge',      'options' => []],
        // News (wiki News-Design): the featured story (the pinned one, else the newest) as a banner,
        // and the latest stories - pictures at full width, headlines in a narrow column.
        'featured'  => ['widths' => ['full', 'two_thirds'],                      'module' => 'news',           'options' => []],
        'news'      => ['widths' => ['full', 'two_thirds', 'half', 'one_third'], 'module' => 'news',           'options' => ['limit' => 4]],
        // Discussion #599: this person's links (System -> Links, for the portal), as tiles - not drawn
        // for someone with none. Never in a template: an administrator places it.
        'links'     => ['widths' => ['full', 'two_thirds', 'half', 'one_third'], 'module' => null,             'options' => ['limit' => 8]],
    ];
}

/**
 * A block's height (Ed, 25 Dec 2026: "some things are more useful if they are taller").
 * 'auto' (the default) is as tall as its content, as always; the others fix the height
 * (self-service.css "Block heights") and the content scrolls inside it. Only for the
 * blocks that are a panel with a heading (PORTAL_DESIGN_TALL) - a welcome line or a
 * row of buttons has no inside to scroll.
 */
// 'fill' (Ed, 25 Dec 2026, on the guide's mock-ups: "I love the layouts just not the gaps"):
// the block stretches so its column ends level with the tallest column in its section.
const PORTAL_DESIGN_HEIGHTS = ['auto', 'small', 'medium', 'tall', 'xtall', 'fill'];
const PORTAL_DESIGN_TALL = ['training', 'overview', 'tickets', 'requests', 'status', 'articles', 'news'];

/** One widget entry with its options filled from the defaults. */
function portalDesignWidget(string $type, array $options = [], string $title = ''): array
{
    $defaults = portalDesignWidgets()[$type]['options'] ?? [];
    if (in_array($type, PORTAL_DESIGN_TALL, true)) $defaults['height'] = 'auto';
    return ['widget' => $type, 'title' => $title, 'options' => array_merge($defaults, array_intersect_key($options, $defaults))];
}

/**
 * A template as a design. $settings is selfServicePortalSettings(): the Cards button
 * labels and highlighted button live there until a design is stored.
 *
 * TRAP: Classic must draw EXACTLY the page 7.8.0 drew - same blocks, same order,
 * tickets unlimited (ten). tests/portal-designer.php compares it with the page.
 */
function portalDesignTemplate(string $template, array $settings = []): array
{
    if ($template === 'cards') {
        $actions = portalDesignWidget('actions', [
            'service_label' => (string)($settings['cards_service_label'] ?? ''),
            'help_label'    => (string)($settings['cards_help_label'] ?? ''),
            'primary'       => (string)($settings['cards_primary_action'] ?? 'service'),
        ]);
        return ['tenant_id' => 0, 'look' => 'cards', 'template' => 'cards', 'stored' => false, 'style' => portalDesignStyle([]), 'menu' => portalDesignMenu([]), 'sections' => [
            ['layout' => 'two_one', 'columns' => [[portalDesignWidget('welcome')], [$actions]]],
            ['layout' => 'one',     'columns' => [[portalDesignWidget('approvals'), portalDesignWidget('training')]]],
            ['layout' => 'two_one', 'columns' => [
                [portalDesignWidget('tickets', ['limit' => 6, 'show_more' => true]), portalDesignWidget('requests', ['limit' => 6, 'show_more' => true])],
                [portalDesignWidget('overview'), portalDesignWidget('status'), portalDesignWidget('articles')],
            ]],
        ]];
    }
    return ['tenant_id' => 0, 'look' => 'classic', 'template' => 'classic', 'stored' => false, 'style' => portalDesignStyle([]), 'menu' => portalDesignMenu([]), 'sections' => [
        ['layout' => 'one', 'columns' => [[
            portalDesignWidget('welcome'), portalDesignWidget('approvals'), portalDesignWidget('actions'),
            portalDesignWidget('training'), portalDesignWidget('counts'), portalDesignWidget('requests'),
        ]]],
        ['layout' => 'two_one', 'columns' => [[portalDesignWidget('tickets')], [portalDesignWidget('status')]]],
        ['layout' => 'one',     'columns' => [[portalDesignWidget('articles')]]],
    ]];
}

/** True once Database Verification has created the designer's tables. */
function portalDesignReady(PDO $conn): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $conn->query('SELECT 1 FROM portal_design_widgets LIMIT 0');
        return $ready = true;
    } catch (Throwable $e) {
        return $ready = false;
    }
}

/** True once Database Verification has added the style column (stage 3). */
function portalDesignHasStyle(PDO $conn): bool
{
    static $has = null;
    if ($has !== null) return $has;
    try {
        $conn->query('SELECT style FROM portal_designs LIMIT 0');
        return $has = true;
    } catch (Throwable $e) {
        return $has = false;
    }
}

/** True once Database Verification has added the menu column. */
function portalDesignHasMenu(PDO $conn): bool
{
    static $has = null;
    if ($has !== null) return $has;
    try {
        $conn->query('SELECT menu FROM portal_designs LIMIT 0');
        return $has = true;
    } catch (Throwable $e) {
        return $has = false;
    }
}

/** The stored design for exactly this tenant (0 = the default), or null. */
function portalDesignLoad(PDO $conn, int $tenantId): ?array
{
    if (!portalDesignReady($conn)) return null;
    // SELECT *: the style column (stage 3) may not exist yet on an install that has not
    // run Database Verification since; a missing one reads as the default style.
    $d = $conn->prepare('SELECT * FROM portal_designs WHERE tenant_id = ?');
    $d->execute([$tenantId]);
    $row = $d->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;

    $sections = [];
    $s = $conn->prepare('SELECT id, layout FROM portal_design_sections WHERE design_id = ? ORDER BY sort_order, id');
    $s->execute([(int)$row['id']]);
    $w = $conn->prepare('SELECT col, widget, title, options FROM portal_design_widgets WHERE section_id = ? ORDER BY col, sort_order, id');
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $sec) {
        $layout = isset(PORTAL_DESIGN_LAYOUTS[$sec['layout']]) ? $sec['layout'] : 'one';
        $columns = array_fill(0, count(PORTAL_DESIGN_LAYOUTS[$layout]), []);
        $w->execute([(int)$sec['id']]);
        foreach ($w->fetchAll(PDO::FETCH_ASSOC) as $wr) {
            $col = (int)$wr['col'];
            if (!isset($columns[$col]) || !isset(portalDesignWidgets()[$wr['widget']])) continue;   // a layout shrank, or a widget was retired
            $opts = json_decode((string)$wr['options'], true);
            $columns[$col][] = portalDesignWidget($wr['widget'], is_array($opts) ? $opts : [], (string)($wr['title'] ?? ''));
        }
        $sections[] = ['layout' => $layout, 'columns' => $columns];
    }
    return [
        'tenant_id' => (int)$row['tenant_id'],
        'look'      => in_array($row['look'], PORTAL_DESIGN_LOOKS, true) ? $row['look'] : 'classic',
        'template'  => (string)$row['template'],
        'stored'    => true,
        'style'     => portalDesignStyle(json_decode((string)($row['style'] ?? ''), true)),
        'menu'      => portalDesignMenu(json_decode((string)($row['menu'] ?? ''), true)),
        'sections'  => $sections,
    ];
}

/**
 * The design a person on this company sees: their company's, else the default, else
 * the template the Appearance settings name. Never fails: a broken read falls back.
 *
 * @param int $tenantId  the person's company (users.tenant_id), 0 when not known
 */
function portalDesignFor(PDO $conn, int $tenantId, ?array $settings = null): array
{
    try {
        if ($tenantId > 0 && ($d = portalDesignLoad($conn, $tenantId))) return $d;
        if ($d = portalDesignLoad($conn, 0)) return $d;
    } catch (Throwable $e) {
        // fall through to the template - the portal must render
    }
    $settings = $settings ?? selfServicePortalSettings($conn);
    return portalDesignTemplate(($settings['home_layout'] ?? 'classic') === 'cards' ? 'cards' : 'classic', $settings);
}

/** The design for a signed-in portal user - their company comes from their own row. */
function portalDesignForUser(PDO $conn, int $userId, ?array $settings = null): array
{
    $tenant = 0;
    try {
        $q = $conn->prepare('SELECT tenant_id FROM users WHERE id = ?');
        $q->execute([$userId]);
        $tenant = (int)($q->fetchColumn() ?: 0);
    } catch (Throwable $e) {
        $tenant = 0;
    }
    return portalDesignFor($conn, $tenant, $settings);
}

/**
 * What is wrong with a design, in plain words; an empty list means it can be stored.
 * Checks: a known look, known layouts, the right number of columns, known widgets,
 * each widget at most once, each in a column it fits, titles and labels at most 60
 * characters with no control characters, and option values of the right kind.
 */
function portalDesignValidate(array $design): array
{
    $errors = [];
    $widgets = portalDesignWidgets();
    if (!in_array($design['look'] ?? '', PORTAL_DESIGN_LOOKS, true)) $errors[] = 'Unknown look.';
    foreach (($design['style'] ?? []) as $k => $v) {
        if ($k === 'accent') {
            if ($v !== '' && !(is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', $v))) $errors[] = 'The accent colour must be a colour such as #0369a1.';
        } elseif ($k === 'footer_text') {
            if (!is_string($v) || !preg_match('/^[^\x00-\x1F\x7F]{0,200}$/u', $v)) $errors[] = 'The footer text must be at most 200 characters on one line.';
        } elseif (!isset(PORTAL_DESIGN_STYLE[$k])) {
            $errors[] = "Unknown style option $k.";
        } elseif (!in_array($v, PORTAL_DESIGN_STYLE[$k], true)) {
            $errors[] = "Unknown choice for $k.";
        }
    }
    foreach (($design['menu'] ?? []) as $k => $item) {
        if (!in_array($k, PORTAL_DESIGN_MENU, true)) { $errors[] = "Unknown menu item $k."; continue; }
        $label = is_array($item) ? ($item['label'] ?? '') : null;
        if (!is_string($label) || !preg_match('/^[^\x00-\x1F\x7F]{0,40}$/u', $label)) $errors[] = 'A menu name must be at most 40 characters on one line.';
        if ($k === 'dashboard' && !empty($item['hidden'])) $errors[] = 'The home page cannot be hidden from the menu.';
    }
    $sections = $design['sections'] ?? null;
    if (!is_array($sections) || !$sections) return array_merge($errors, ['A design needs at least one section.']);
    if (count($sections) > 30) $errors[] = 'A design can have at most 30 sections.';
    $seen = [];
    $text = function ($v): bool { return is_string($v) && ($v === '' || preg_match('/^[^\x00-\x1F\x7F]{1,60}$/u', $v)); };
    foreach (array_values($sections) as $si => $sec) {
        $n = $si + 1;
        $layout = $sec['layout'] ?? '';
        if (!isset(PORTAL_DESIGN_LAYOUTS[$layout])) { $errors[] = "Section $n: unknown layout."; continue; }
        $widths = PORTAL_DESIGN_LAYOUTS[$layout];
        $columns = $sec['columns'] ?? null;
        if (!is_array($columns) || count($columns) !== count($widths)) { $errors[] = "Section $n: needs " . count($widths) . ' column(s).'; continue; }
        foreach (array_values($columns) as $ci => $col) {
            if (!is_array($col)) { $errors[] = "Section $n: a column is not a list."; continue; }
            foreach ($col as $w) {
                $type = is_array($w) ? (string)($w['widget'] ?? '') : '';
                if (!isset($widgets[$type])) { $errors[] = "Section $n: unknown widget."; continue; }
                if (isset($seen[$type])) $errors[] = "The $type widget is used twice - each widget can appear once.";
                $seen[$type] = true;
                if (!in_array($widths[$ci], $widgets[$type]['widths'], true)) $errors[] = "Section $n: the $type widget does not fit a {$widths[$ci]} column.";
                if (!$text($w['title'] ?? '')) $errors[] = "The $type widget's heading must be at most 60 characters.";
                foreach (($w['options'] ?? []) as $k => $v) {
                    $known = $widgets[$type]['options'] + (in_array($type, PORTAL_DESIGN_TALL, true) ? ['height' => 'auto'] : []);
                    $def = $known[$k] ?? null;
                    if ($def === null && !array_key_exists($k, $known)) { $errors[] = "The $type widget has no option $k."; continue; }
                    if (is_bool($def) && !is_bool($v)) $errors[] = "The $type widget's $k must be on or off.";
                    elseif (is_int($def) && (!is_int($v) || $v < 0 || $v > 50)) $errors[] = "The $type widget's $k must be a number from 0 to 50.";
                    elseif ($k === 'primary' && !in_array($v, ['none', 'service', 'help'], true)) $errors[] = 'Unknown highlighted button.';
                    elseif ($k === 'height' && !in_array($v, PORTAL_DESIGN_HEIGHTS, true)) $errors[] = "The $type widget's height must be one of the sizes offered.";
                    elseif ($k === 'display' && !in_array($v, ['bars', 'tiles'], true)) $errors[] = 'The ticket counts can be shown as bars or tiles.';
                    elseif ($k === 'tagline') {   // GH #645: one line, longer than a heading
                        if (!is_string($v) || !preg_match('/^[^\x00-\x1F\x7F]{0,160}$/u', $v)) $errors[] = 'The welcome tagline must be at most 160 characters on one line.';
                    }
                    elseif (is_array($def)) {
                        // captions: status id => one line of your own, at most 40 characters.
                        $okList = is_array($v) && count($v) <= 50;
                        foreach (($okList ? $v : []) as $ck => $cv) {
                            if (!ctype_digit((string)$ck) || !is_string($cv) || !preg_match('/^[^\x00-\x1F\x7F]{0,40}$/u', $cv)) $okList = false;
                        }
                        if (!$okList) $errors[] = "The $type widget's $k must each be at most 40 characters on one line.";
                    }
                    elseif (is_string($def) && $k !== 'primary' && !$text($v)) $errors[] = "The $type widget's $k must be at most 60 characters.";
                }
            }
        }
    }
    return $errors;
}

/**
 * Store a design for one tenant (0 = the default), replacing what was there, in one
 * transaction. Returns the errors (nothing stored) or [] on success.
 */
function portalDesignSave(PDO $conn, int $tenantId, array $design, ?int $analystId = null): array
{
    $errors = portalDesignValidate($design);
    if ($errors) return $errors;
    if (!portalDesignReady($conn)) return ['Run Database Verification first.'];
    $template = in_array($design['template'] ?? '', PORTAL_DESIGN_TEMPLATES, true) ? $design['template'] : '';
    $own = !$conn->inTransaction();
    if ($own) $conn->beginTransaction();
    try {
        portalDesignDelete($conn, $tenantId);
        $conn->prepare('INSERT INTO portal_designs (tenant_id, look, template, updated_by, created_datetime, updated_datetime) VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())')
             ->execute([$tenantId, $design['look'], $template, $analystId]);
        $designId = (int)$conn->lastInsertId();
        if (portalDesignHasStyle($conn)) {
            // Every option at its default is stored as NULL: "no style chosen" (Feature Bingo reads it).
            $st = portalDesignStyle($design['style'] ?? []);
            $conn->prepare('UPDATE portal_designs SET style = ? WHERE id = ?')
                 ->execute([portalDesignStyleClasses($st) || $st['footer_text'] !== '' ? json_encode($st) : null, $designId]);
        }
        if (portalDesignHasMenu($conn)) {
            $menu = portalDesignMenu($design['menu'] ?? []);
            $conn->prepare('UPDATE portal_designs SET menu = ? WHERE id = ?')
                 ->execute([portalDesignMenuIsDefault($menu) ? null : json_encode($menu), $designId]);
        }
        $sIns = $conn->prepare('INSERT INTO portal_design_sections (design_id, sort_order, layout) VALUES (?, ?, ?)');
        $wIns = $conn->prepare('INSERT INTO portal_design_widgets (section_id, col, sort_order, widget, title, options) VALUES (?, ?, ?, ?, ?, ?)');
        foreach (array_values($design['sections']) as $si => $sec) {
            $sIns->execute([$designId, $si, $sec['layout']]);
            $sectionId = (int)$conn->lastInsertId();
            foreach (array_values($sec['columns']) as $ci => $col) {
                foreach (array_values($col) as $wi => $w) {
                    $full = portalDesignWidget($w['widget'], $w['options'] ?? [], (string)($w['title'] ?? ''));
                    $wIns->execute([$sectionId, $ci, $wi, $full['widget'], $full['title'] !== '' ? $full['title'] : null, json_encode($full['options'])]);
                }
            }
        }
        if ($own) $conn->commit();
    } catch (Throwable $e) {
        if ($own && $conn->inTransaction()) $conn->rollBack();
        throw $e;
    }
    return [];
}

/** Remove a tenant's stored design, so it falls back (to the default, or the template). */
function portalDesignDelete(PDO $conn, int $tenantId): void
{
    if (!portalDesignReady($conn)) return;
    $q = $conn->prepare('SELECT id FROM portal_designs WHERE tenant_id = ?');
    $q->execute([$tenantId]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $designId) {
        $conn->prepare('DELETE w FROM portal_design_widgets w JOIN portal_design_sections s ON s.id = w.section_id WHERE s.design_id = ?')->execute([(int)$designId]);
        $conn->prepare('DELETE FROM portal_design_sections WHERE design_id = ?')->execute([(int)$designId]);
        $conn->prepare('DELETE FROM portal_designs WHERE id = ?')->execute([(int)$designId]);
    }
}
