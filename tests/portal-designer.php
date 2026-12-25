<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The portal designer's page model (includes/portal_designer.php, wiki
 * Portal-Designer-Design, GH #604) - stage 1.
 *
 *   php tests/portal-designer.php        (a TEST install, never a real one)
 *
 * What it proves:
 *   - the Classic template is exactly the 7.8.0 page, block for block, and Cards is
 *     #619's arrangement with the Appearance button settings;
 *   - portalDesignValidate() refuses what would break the page or is not allowed: an
 *     unknown look, layout or widget, the wrong number of columns, a widget twice
 *     (its ids would repeat), a widget in a column it does not fit, a heading or
 *     label over 60 characters, an option of the wrong kind;
 *   - which design a person sees: their company's, else the default, else the
 *     template - and never another company's; removing a company's design falls back;
 *   - a portal user's company comes from their own row (users.tenant_id);
 *   - deleting a design takes its sections and widgets with it (the foreign keys).
 *
 * Writes, and removes in a finally block: designs for two made-up companies
 * (990001, 990002), one portal user "zz-designer@example.invalid". A stored default
 * design that was there before is put back exactly.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/portal_designer.php';

$pass = 0; $fail = 0;
/**
 * Records and prints one PASS or FAIL line.
 *
 * @param string $what  what is being checked, in a few words
 * @param bool $cond  true when the check passed
 * @param string $detail  shown after a failure - the values that disagreed
 */
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}

/** A design as a short string: "one[welcome,actions] two_one[tickets|status]". */
function shape(array $d): string {
    return implode(' ', array_map(function ($s) {
        return $s['layout'] . '[' . implode('|', array_map(function ($c) {
            return implode(',', array_column($c, 'widget'));
        }, $s['columns'])) . ']';
    }, $d['sections']));
}

/** True when validating $design gives an error containing $needle. */
function refuses(array $design, string $needle): bool {
    foreach (portalDesignValidate($design) as $e) if (stripos($e, $needle) !== false) return true;
    return false;
}

echo "\nPortal designer - the page model (GH #604, stage 1)\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$db = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
echo "  database: $db\n";
if (!preg_match('/test/i', $db)) { echo "  STOP  this test stores portal designs; run it only on a test install\n"; exit(1); }
if (!portalDesignReady($conn)) { echo "  STOP  run Database Verification first (the portal_design tables are missing)\n"; exit(1); }

$A = 990001; $B = 990002;
$defaultBefore = portalDesignLoad($conn, 0);
$userId = 0;
try {
    echo "\nThe templates\n";
    $classic = portalDesignTemplate('classic');
    ok('Classic is the 7.8.0 page, block for block',
        shape($classic) === 'one[welcome,approvals,actions,training,counts,requests] two_one[tickets|status] one[articles]', shape($classic));
    ok('Classic shows every recent ticket the API returns, with no Show more',
        $classic['sections'][1]['columns'][0][0]['options'] === ['limit' => 0, 'show_more' => false, 'height' => 'auto']);
    ok('Classic highlights neither button', $classic['sections'][0]['columns'][0][2]['options']['primary'] === 'none');
    $cards = portalDesignTemplate('cards', ['cards_service_label' => 'ZZ Order', 'cards_help_label' => '', 'cards_primary_action' => 'help']);
    ok("Cards is #619's arrangement",
        shape($cards) === 'two_one[welcome|actions] one[approvals,training] two_one[tickets,requests|overview,status,articles]', shape($cards));
    $act = $cards['sections'][0]['columns'][1][0]['options'];
    ok('Cards takes the button labels and the highlighted button from Appearance', $act['service_label'] === 'ZZ Order' && $act['help_label'] === '' && $act['primary'] === 'help', json_encode($act));
    ok('Cards shows six recent tickets with Show more', $cards['sections'][2]['columns'][0][0]['options'] === ['limit' => 6, 'show_more' => true, 'height' => 'auto']);
    ok('both templates pass their own checks', portalDesignValidate($classic) === [] && portalDesignValidate($cards) === [], json_encode([portalDesignValidate($classic), portalDesignValidate($cards)]));

    echo "\nThe checks (portalDesignValidate)\n";
    $bad = $cards; $bad['look'] = 'neon';
    ok('an unknown look is refused', refuses($bad, 'look'));
    $bad = $cards; $bad['sections'][] = ['layout' => 'quarters', 'columns' => [[]]];
    ok('an unknown layout is refused', refuses($bad, 'unknown layout'));
    $bad = $cards; $bad['sections'][0]['columns'] = [[portalDesignWidget('welcome')]];
    ok('a section with the wrong number of columns is refused', refuses($bad, 'column(s)'));
    $bad = $cards; $bad['sections'][1]['columns'][0][] = ['widget' => 'weather', 'title' => '', 'options' => []];
    ok('an unknown widget is refused', refuses($bad, 'unknown widget'));
    $bad = $cards; $bad['sections'][1]['columns'][0][] = portalDesignWidget('status');
    ok('a widget used twice is refused (its ids would repeat on the page)', refuses($bad, 'used twice'));
    $bad = $cards; $bad['sections'][2]['columns'][1][] = portalDesignWidget('counts');
    ok('a widget in a column it does not fit is refused (counts at one third)', refuses($bad, 'does not fit'));
    $bad = $cards; $bad['sections'][2]['columns'][0][0]['title'] = str_repeat('x', 61);
    ok('a heading over 60 characters is refused', refuses($bad, 'heading'));
    $bad = $cards; $bad['sections'][2]['columns'][0][0]['title'] = "Line\nbreak";
    ok('a heading with a control character is refused', refuses($bad, 'heading'));
    $bad = $cards; $bad['sections'][2]['columns'][0][0]['options']['limit'] = '6';
    ok('a number option given as text is refused', refuses($bad, 'number'));
    $bad = $cards; $bad['sections'][2]['columns'][0][0]['options']['show_more'] = 1;
    ok('an on/off option given as a number is refused', refuses($bad, 'on or off'));
    $bad = $cards; $bad['sections'][0]['columns'][1][0]['options']['primary'] = 'both';
    ok('an unknown highlighted button is refused', refuses($bad, 'highlighted'));
    $bad = $cards; $bad['sections'][2]['columns'][0][0]['options']['colour'] = 'red';
    ok('an option a widget does not have is refused', refuses($bad, 'no option'));
    $bad = $cards; $bad['sections'] = [];
    ok('an empty design is refused', refuses($bad, 'at least one section'));
    ok('a design that cannot be stored is not stored', portalDesignSave($conn, $A, ['look' => 'neon'] + $cards) !== [] && portalDesignLoad($conn, $A) === null);

    echo "\nStoring, and who sees which design\n";
    $mine = $cards;
    $mine['sections'][2]['columns'][0][0]['title'] = 'ZZ Your calls';
    ok("company A's design is stored", portalDesignSave($conn, $A, $mine) === []);
    $back = portalDesignLoad($conn, $A);
    ok('it reads back the same - layouts, widgets, order, heading, options',
        $back && shape($back) === shape($mine) && $back['look'] === 'cards' && $back['stored'] === true
        && $back['sections'][2]['columns'][0][0]['title'] === 'ZZ Your calls'
        && $back['sections'][2]['columns'][0][0]['options'] === ['limit' => 6, 'show_more' => true, 'height' => 'auto'], $back ? shape($back) : 'null');
    if ($defaultBefore) portalDesignDelete($conn, 0);
    $settings = ['home_layout' => 'classic'];
    ok('company A sees its own design', portalDesignFor($conn, $A, $settings)['tenant_id'] === $A);
    ok('company B, with none, sees the template - not company A\'s', portalDesignFor($conn, $B, $settings)['stored'] === false
        && shape(portalDesignFor($conn, $B, $settings)) === shape($classic));
    ok('someone with no company sees the template', portalDesignFor($conn, 0, $settings)['stored'] === false);
    ok('with Cards chosen in Appearance, the template is Cards', shape(portalDesignFor($conn, 0, ['home_layout' => 'cards'])) === shape($cards));
    ok('a stored default design is stored', portalDesignSave($conn, 0, $classic) === []);
    ok('company B now sees the stored default', ($d = portalDesignFor($conn, $B, ['home_layout' => 'cards'])) && $d['stored'] === true && $d['tenant_id'] === 0);
    ok('company A still sees its own', portalDesignFor($conn, $A, $settings)['tenant_id'] === $A);
    portalDesignDelete($conn, $A);
    ok("removing company A's design falls back to the default", ($d = portalDesignFor($conn, $A, $settings)) && $d['tenant_id'] === 0 && $d['stored'] === true);
    ok('saving again replaces, never duplicates (one design per company)', portalDesignSave($conn, 0, $cards) === []
        && (int)$conn->query('SELECT COUNT(*) FROM portal_designs WHERE tenant_id = 0')->fetchColumn() === 1
        && shape(portalDesignLoad($conn, 0)) === shape($cards));

    echo "\nA portal user's company comes from their own row\n";
    $conn->prepare("INSERT INTO users (email, display_name, is_active, tenant_id, created_at) VALUES ('zz-designer@example.invalid', 'ZZ Designer', 1, ?, UTC_TIMESTAMP())")->execute([$B]);
    $userId = (int)$conn->lastInsertId();
    ok("company B's person sees the default while B has none", portalDesignForUser($conn, $userId, $settings)['tenant_id'] === 0);
    portalDesignSave($conn, $B, $classic);
    ok("and company B's design once it has one", portalDesignForUser($conn, $userId, $settings)['tenant_id'] === $B);

    echo "\nThe style (stage 3)\n";
    $def = portalDesignStyle([]);
    ok('every option starts at its first choice, the look\'s own', $def['scheme'] === 'portal' && $def['cards'] === 'look' && $def['width'] === 'full' && $def['footer'] === 'none' && $def['accent'] === '' && $def['footer_text'] === '');
    ok('the default style adds no class at all (nothing changes, no style sheet is loaded)', portalDesignStyleClasses($def) === []);
    ok('a template carries the default style', portalDesignTemplate('classic')['style'] === $def && portalDesignTemplate('cards')['style'] === $def);
    $cls = portalDesignStyleClasses(['scheme' => 'berry', 'button_fill' => 'outline', 'footer' => 'sticky']);
    ok('each choice is a class, underscores as hyphens, plus pds-schemed for a scheme',
        $cls === ['pds-scheme-berry', 'pds-button-fill-outline', 'pds-footer-sticky', 'pds-schemed'], implode(' ', $cls));
    ok('an unknown stored choice reads as the default', portalDesignStyle(['corners' => 'wobbly'])['corners'] === 'look');
    ok('"your own colour" with no colour chosen adds nothing', portalDesignStyleClasses(['scheme' => 'custom']) === []);
    ok('a light custom colour gets dark ink (yellow #facc15)', portalDesignStyleVars(['scheme' => 'custom', 'accent' => '#facc15']) === '--pds-accent:#facc15;--pds-ink:#111111;');
    ok('a dark custom colour gets white ink (navy #1e3a8a)', portalDesignStyleVars(['scheme' => 'custom', 'accent' => '#1E3A8A']) === '--pds-accent:#1e3a8a;--pds-ink:#ffffff;');
    ok('no custom colour, no variables', portalDesignStyleVars(['scheme' => 'ocean', 'accent' => '#facc15']) === '');
    $bad = $classic; $bad['style'] = ['sparkle' => 'yes'];
    ok('an unknown style option is refused', refuses($bad, 'unknown style option'));
    $bad = $classic; $bad['style'] = ['header' => 'neon'];
    ok('an unknown choice is refused', refuses($bad, 'unknown choice'));
    $bad = $classic; $bad['style'] = ['accent' => 'red; background:url(x)'];
    ok('an accent that is not a #rrggbb colour is refused', refuses($bad, 'accent colour'));
    $bad = $classic; $bad['style'] = ['footer_text' => "Line one\nLine two"];
    ok('footer text over two lines is refused', refuses($bad, 'footer text'));
    $bad = $classic; $bad['style'] = ['footer_text' => str_repeat('x', 201)];
    ok('footer text over 200 characters is refused', refuses($bad, 'footer text'));
    $styled = $classic;
    $styled['style'] = ['scheme' => 'custom', 'accent' => '#0f766e', 'corners' => 'round', 'footer' => 'plain', 'footer_text' => 'ZZ IT desk - call 0123'];
    ok('a styled design is stored', portalDesignSave($conn, $A, $styled) === []);
    $back = portalDesignLoad($conn, $A);
    ok('and its style reads back exactly', $back && $back['style']['scheme'] === 'custom' && $back['style']['accent'] === '#0f766e'
        && $back['style']['corners'] === 'round' && $back['style']['footer_text'] === 'ZZ IT desk - call 0123' && $back['style']['cards'] === 'look',
        $back ? json_encode($back['style']) : 'null');
    portalDesignDelete($conn, $A);

    echo "\nBlock heights\n";
    ok('a panel block takes a height, Automatic by default', portalDesignWidget('tickets')['options']['height'] === 'auto');
    ok('a block with no inside to scroll (welcome) takes none', !array_key_exists('height', portalDesignWidget('welcome')['options']));
    $bad = $cards; $bad['sections'][2]['columns'][0][0]['options']['height'] = 'gigantic';
    ok('an unknown height is refused', refuses($bad, 'height'));
    $bad = $cards; $bad['sections'][0]['columns'][0][0]['options']['height'] = 'tall';
    ok('a height on a block that takes none is refused', refuses($bad, 'no option height'));
    $tall = $cards; $tall['sections'][2]['columns'][1][1]['options']['height'] = 'xtall';
    $fill = $cards; $fill['sections'][2]['columns'][1][2]['options']['height'] = 'fill';
    ok('Fill the column is a height a design can use', portalDesignValidate($fill) === [], json_encode(portalDesignValidate($fill)));
    ok('a tall block is stored and reads back', portalDesignSave($conn, $A, $tall) === [] && portalDesignLoad($conn, $A)['sections'][2]['columns'][1][1]['options']['height'] === 'xtall');
    portalDesignDelete($conn, $A);

    echo "\nTicket counts as tiles\n";
    ok('the ticket counts default to bars, with no captions', portalDesignWidget('counts')['options']['display'] === 'bars' && portalDesignWidget('counts')['options']['captions'] === []);
    $t = $classic; $t['sections'][0]['columns'][0][4]['options'] = ['display' => 'tiles', 'captions' => ['3' => 'Reply requested']];
    ok('tiles with a caption of your own is a valid design', portalDesignValidate($t) === [], json_encode(portalDesignValidate($t)));
    $bad = $t; $bad['sections'][0]['columns'][0][4]['options']['display'] = 'pie';
    ok('an unknown way to show them is refused', refuses($bad, 'bars or tiles'));
    $bad = $t; $bad['sections'][0]['columns'][0][4]['options']['captions'] = ['3' => str_repeat('x', 41)];
    ok('a caption over 40 characters is refused', refuses($bad, '40 characters'));
    $bad = $t; $bad['sections'][0]['columns'][0][4]['options']['captions'] = ['open' => 'x'];
    ok('a caption not keyed by a status id is refused', refuses($bad, '40 characters'));
    ok('tiles and captions are stored and read back', portalDesignSave($conn, $A, $t) === [] && portalDesignLoad($conn, $A)['sections'][0]['columns'][0][4]['options']['captions'] == ['3' => 'Reply requested']);
    portalDesignDelete($conn, $A);

    echo "\nThe menu (your own names, hidden items)\n";
    $m = portalDesignMenu([]);
    ok('every menu item starts with no name of its own and shown', count($m) === count(PORTAL_DESIGN_MENU) && $m['tickets'] === ['label' => '', 'hidden' => false]);
    ok('a menu that changes nothing counts as the default', portalDesignMenuIsDefault($m));
    ok('the home page can never be hidden, even if a stored menu says so', portalDesignMenu(['dashboard' => ['hidden' => true]])['dashboard']['hidden'] === false);
    $bad = $classic; $bad['menu'] = ['dashboard' => ['label' => '', 'hidden' => true]];
    ok('hiding the home page is refused on save', refuses($bad, 'home page cannot be hidden'));
    $bad = $classic; $bad['menu'] = ['tickets' => ['label' => str_repeat('x', 41)]];
    ok('a menu name over 40 characters is refused', refuses($bad, 'menu name'));
    $bad = $classic; $bad['menu'] = ['secret_page' => ['label' => 'x']];
    ok('an unknown menu item is refused', refuses($bad, 'unknown menu item'));
    $named = $classic; $named['menu'] = ['tickets' => ['label' => 'ZZ My calls', 'hidden' => false], 'help' => ['label' => '', 'hidden' => true]];
    ok('a design with its own menu is stored', portalDesignSave($conn, $A, $named) === []);
    $back = portalDesignLoad($conn, $A);
    ok('and the names and hidden items read back', $back && $back['menu']['tickets']['label'] === 'ZZ My calls' && $back['menu']['help']['hidden'] === true && $back['menu']['dashboard']['hidden'] === false);
    portalDesignDelete($conn, $A);

    echo "\nThe foreign keys\n";
    $id = (int)$conn->query("SELECT id FROM portal_designs WHERE tenant_id = $B")->fetchColumn();
    $conn->prepare('DELETE FROM portal_designs WHERE id = ?')->execute([$id]);
    $orphans = (int)$conn->query("SELECT COUNT(*) FROM portal_design_sections s LEFT JOIN portal_designs d ON d.id = s.design_id WHERE d.id IS NULL")->fetchColumn()
             + (int)$conn->query("SELECT COUNT(*) FROM portal_design_widgets w LEFT JOIN portal_design_sections s ON s.id = w.section_id WHERE s.id IS NULL")->fetchColumn();
    ok('deleting a design deletes its sections and widgets', $orphans === 0, "$orphans orphan rows");
} finally {
    portalDesignDelete($conn, $A);
    portalDesignDelete($conn, $B);
    portalDesignDelete($conn, 0);
    if ($defaultBefore) portalDesignSave($conn, 0, $defaultBefore);
    if ($userId) $conn->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
    $left = (int)$conn->query("SELECT COUNT(*) FROM portal_designs WHERE tenant_id IN ($A, $B)")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM users WHERE email = 'zz-designer@example.invalid'")->fetchColumn();
    ok('nothing left behind, the default design as it was', $left === 0
        && (($defaultBefore === null && portalDesignLoad($conn, 0) === null) || ($defaultBefore !== null && shape(portalDesignLoad($conn, 0)) === shape($defaultBefore))));
}

echo "\n" . str_repeat('=', 70) . "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
