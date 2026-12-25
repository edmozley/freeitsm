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
 * Every widget: the widths it can be drawn at, the portal module it needs (null =
 * always available), and its options with their defaults. A widget is never
 * offered for a column it does not fit.
 */
function portalDesignWidgets(): array
{
    return [
        'welcome'   => ['widths' => ['full', 'two_thirds', 'half'],              'module' => null,             'options' => []],
        'actions'   => ['widths' => ['full', 'two_thirds', 'half', 'one_third'], 'module' => null,
                        // Empty labels = the translated default for the look; primary: which button is filled.
                        'options' => ['service_label' => '', 'help_label' => '', 'primary' => 'none']],
        'approvals' => ['widths' => ['full', 'two_thirds', 'half'],              'module' => null,             'options' => []],
        'training'  => ['widths' => ['full', 'two_thirds'],                      'module' => 'lms',            'options' => []],
        'counts'    => ['widths' => ['full', 'two_thirds'],                      'module' => null,             'options' => []],
        'overview'  => ['widths' => ['two_thirds', 'half', 'one_third'],         'module' => null,             'options' => []],
        // limit 0 = everything the API returns (ten); show_more adds the link / button.
        'tickets'   => ['widths' => ['full', 'two_thirds'],                      'module' => null,             'options' => ['limit' => 0, 'show_more' => false]],
        'requests'  => ['widths' => ['full', 'two_thirds'],                      'module' => 'forms',          'options' => ['limit' => 0, 'show_more' => false]],
        'status'    => ['widths' => ['full', 'two_thirds', 'half', 'one_third'], 'module' => 'service-status', 'options' => []],
        'articles'  => ['widths' => ['full', 'two_thirds', 'half', 'one_third'], 'module' => 'knowledge',      'options' => []],
    ];
}

/** One widget entry with its options filled from the defaults. */
function portalDesignWidget(string $type, array $options = [], string $title = ''): array
{
    $defaults = portalDesignWidgets()[$type]['options'] ?? [];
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
        return ['tenant_id' => 0, 'look' => 'cards', 'template' => 'cards', 'stored' => false, 'sections' => [
            ['layout' => 'two_one', 'columns' => [[portalDesignWidget('welcome')], [$actions]]],
            ['layout' => 'one',     'columns' => [[portalDesignWidget('approvals'), portalDesignWidget('training')]]],
            ['layout' => 'two_one', 'columns' => [
                [portalDesignWidget('tickets', ['limit' => 6, 'show_more' => true]), portalDesignWidget('requests', ['limit' => 6, 'show_more' => true])],
                [portalDesignWidget('overview'), portalDesignWidget('status'), portalDesignWidget('articles')],
            ]],
        ]];
    }
    return ['tenant_id' => 0, 'look' => 'classic', 'template' => 'classic', 'stored' => false, 'sections' => [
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

/** The stored design for exactly this tenant (0 = the default), or null. */
function portalDesignLoad(PDO $conn, int $tenantId): ?array
{
    if (!portalDesignReady($conn)) return null;
    $d = $conn->prepare('SELECT id, tenant_id, look, template FROM portal_designs WHERE tenant_id = ?');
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
                    $def = $widgets[$type]['options'][$k] ?? null;
                    if ($def === null && !array_key_exists($k, $widgets[$type]['options'])) { $errors[] = "The $type widget has no option $k."; continue; }
                    if (is_bool($def) && !is_bool($v)) $errors[] = "The $type widget's $k must be on or off.";
                    elseif (is_int($def) && (!is_int($v) || $v < 0 || $v > 50)) $errors[] = "The $type widget's $k must be a number from 0 to 50.";
                    elseif ($k === 'primary' && !in_array($v, ['none', 'service', 'help'], true)) $errors[] = 'Unknown highlighted button.';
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
