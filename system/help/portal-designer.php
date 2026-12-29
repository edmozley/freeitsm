<?php
/**
 * System Help - Portal home page (the portal designer, GH #604).
 * Arranging the self-service portal's home page: sections, columns, blocks, looks,
 * a design per company, and the templates.
 */
require __DIR__ . '/_init.php';

$helpSlug = 'portal-designer';
require __DIR__ . '/_top.php';
?>

<!-- 1. Overview -->
<div class="help-section" id="overview">
    <div class="help-section-header"><?php echo helpSectionNum('overview'); ?>
        <div>
            <h3>What this page does</h3>
            <p>It arranges the page people land on when they sign in to the self-service portal.</p>
        </div>
    </div>
    <p>How a home page should look is a matter of taste: one organisation wants the request catalogue front and centre, another the knowledge base, another the service status at the top. So rather than one fixed page, you arrange it from <strong>blocks</strong> - the welcome, the action buttons, recent tickets, system status and the rest - placed in <strong>sections</strong> with a column layout.</p>
    <div class="help-note"><strong>Nothing changes until you press Save.</strong> Until a design is saved, the portal shows the template chosen in <strong>System -&gt; Self-service portal -&gt; Appearance -&gt; Home page layout</strong> (Classic, as it has always looked, unless you chose Cards).</div>
    <p><strong>Preview</strong> shows the page as people will see it, with sample content. <strong>Desktop</strong> and <strong>Phone</strong> change its width; <strong>Light</strong> and <strong>Dark</strong> show it in either theme - starting with your own - without changing your own theme.</p>
</div>

<!-- 2. Sections and columns -->
<div class="help-section" id="sections">
    <div class="help-section-header"><?php echo helpSectionNum('sections'); ?>
        <div>
            <h3>Sections and columns</h3>
            <p>The page is a list of sections, top to bottom. Each section has one column layout.</p>
        </div>
    </div>
    <div class="help-table"><table>
        <thead><tr><th>Layout</th><th>Columns</th></tr></thead>
        <tbody>
            <tr><td><strong>One column</strong></td><td>Full width</td></tr>
            <tr><td><strong>Two halves</strong></td><td>Half and half</td></tr>
            <tr><td><strong>Two thirds and one third</strong></td><td>A main column with a narrower one beside it</td></tr>
            <tr><td><strong>One third and two thirds</strong></td><td>The same, the other way round</td></tr>
            <tr><td><strong>Three thirds</strong></td><td>Three equal columns</td></tr>
        </tbody>
    </table></div>
    <p><strong>Add a section</strong> at the bottom of the page; move a section with the arrows, or delete it with the cross - its blocks go back to <strong>Blocks</strong>. Change a section's layout and each block moves to the first new column it fits; any that fit none go back to Blocks, and the page tells you which.</p>
    <p>On a phone every section becomes one column, its columns stacked in order.</p>
</div>

<!-- 3. Blocks -->
<div class="help-section" id="blocks">
    <div class="help-section-header"><?php echo helpSectionNum('blocks'); ?>
        <div>
            <h3>Blocks</h3>
            <p>Drag a block from <strong>Blocks</strong> into a column, or between columns - or pick it from the list at the bottom of a column.</p>
        </div>
    </div>
    <ul>
        <li><strong>Each block can be on the page once.</strong></li>
        <li><strong>A block only goes where it fits.</strong> Each block works at certain widths - Recent tickets needs at least two thirds, the Ticket overview at most two thirds. A column only offers, and only accepts, the blocks that fit it.</li>
        <li><strong>A block with nothing to show is not shown.</strong> Approvals waiting appears only for someone with something to approve, Training to do only for someone with training due, and a block for a module that is switched off for the portal (Knowledge, Service Status, the request catalogue) never appears.</li>
    </ul>
    <p><strong>Edit</strong> on a block opens its options:</p>
    <div class="help-table"><table>
        <thead><tr><th>Option</th><th>On</th><th>What it does</th></tr></thead>
        <tbody>
            <tr><td><strong>Heading</strong></td><td>every block</td><td>Your own words for its heading - "Your calls" instead of "Recent tickets". Left empty, everyone sees the usual heading in their own language. Up to 60 characters. The action buttons, approvals and ticket counts have no heading of their own, so theirs appears above them only when you type one. On Training it replaces the heading, and the number of courses to do follows it.</td></tr>
            <tr><td><strong>Line under the greeting</strong></td><td>Welcome</td><td>Your own line under the greeting - "IT help for every campus" - instead of the usual one. Leave the <strong>Heading</strong> empty to keep the personal "Welcome, <em>name</em>" above it. Up to 160 characters.</td></tr>
            <tr><td><strong>How many to show</strong></td><td>Recent tickets, Your requests</td><td>All (ten tickets at most), or a number</td></tr>
            <tr><td><strong>Show more</strong></td><td>Recent tickets, Your requests</td><td>A link to all their tickets, or a button that shows the rest of their requests</td></tr>
            <tr><td><strong>Height</strong></td><td>every panel block</td><td>Automatic (as tall as what is in it), Small, Medium, Tall, Extra tall, or <strong>Fill the column</strong> - the block stretches so its column ends level with the columns beside it, with no ragged gaps. A taller block shows more without making the page longer; what does not fit scrolls inside it. In the preview, drag a block's bottom edge to change it.</td></tr>
            <tr><td><strong>Show as</strong></td><td>Ticket counts</td><td><strong>Bars</strong> (a coloured edge, as always) or <strong>Tiles</strong> - each status as a tile with its name, the number and a line under it, and an <em>All tickets</em> tile. The line is worked out from the status - <em>Needs attention</em> for the status new tickets start in, <em>Waiting on something</em> for one that pauses the SLA, <em>Being worked on</em> otherwise - or your own words, one per status (40 characters). The starting status is tinted while it has tickets.</td></tr>
            <tr><td><strong>Button words</strong></td><td>Action buttons</td><td>Your own words for <em>Request a service</em> and <em>Get IT help</em>; empty = the usual words in each person's language</td></tr>
            <tr><td><strong>Highlighted button</strong></td><td>Action buttons</td><td>Which of the two is filled in the portal's colour, or neither</td></tr>
        </tbody>
    </table></div>
</div>

<!-- 4. Looks and templates -->
<div class="help-section" id="looks">
    <div class="help-section-header"><?php echo helpSectionNum('looks'); ?>
        <div>
            <h3>Looks and templates</h3>
            <p>The <strong>look</strong> is the style; a <strong>template</strong> is a whole page to start from.</p>
        </div>
    </div>
    <ul>
        <li><strong>Classic</strong> - the portal as it has always looked: flat panels, a main column beside a narrower one.</li>
        <li><strong>Cards</strong> - softer, rounded cards with the portal's colour, the two action buttons large beside the welcome (contributed by @azmix2000).</li>
    </ul>
    <p><strong>Start from</strong> a template and press <strong>Use</strong> to replace what is on the canvas with it - then change anything. Nothing is saved until you press Save, and Classic is always there to go back to.</p>
</div>

<!-- 4b. Style -->
<div class="help-section" id="style">
    <div class="help-section-header"><?php echo helpSectionNum('style'); ?>
        <div>
            <h3>Style</h3>
            <p>How the whole portal looks - every page, not only the home page. Open <strong>Style</strong> beside Blocks; the preview shows each change straight away.</p>
        </div>
    </div>
    <div class="help-table"><table>
        <thead><tr><th>Group</th><th>Choices</th></tr></thead>
        <tbody>
            <tr><td><strong>Colour</strong></td><td>A colour scheme - Ocean, Forest, Sunset, Berry, Violet, Slate, Graphite - or <strong>Your own</strong> colour from a colour picker. Each scheme has a light and a dark version, checked to stay readable; with your own colour, FreeITSM picks dark or white text on it by how light it is.</td></tr>
            <tr><td><strong>Header</strong></td><td>Standard, gradient, glass (see-through) or light; compact, standard or tall; menu buttons as pills, underlined or plain text</td></tr>
            <tr><td><strong>Page</strong></td><td>A plain background, a soft wash, a colour mesh or dusk; full width or a narrower page; compact or roomy spacing. In dark mode dusk is drawn deeper, so the cards still stand out against it.</td></tr>
            <tr><td><strong>Cards</strong></td><td>Flat, outlined, raised, glass or with tinted headings; corners from sharp to extra round; shadows from none to floating</td></tr>
            <tr><td><strong>Text</strong></td><td>Modern, friendly, rounded, classic serif or elegant serif; smaller or larger text; light, bold or heavy headings</td></tr>
            <tr><td><strong>Buttons</strong></td><td>Square, rounded or pill; filled, outlined or a soft tint; small or large</td></tr>
            <tr><td><strong>Tables and badges</strong></td><td>Lined, striped, plain or boxed tables; solid or outlined status badges, or square corners</td></tr>
            <tr><td><strong>Footer</strong></td><td>None, at the end of the page, or always at the bottom of the window - with your own text, up to 200 characters</td></tr>
        </tbody>
    </table></div>
    <p>Every option starts at <em>as the look draws it</em>, which changes nothing. <strong>Reset</strong> puts them all back. A template you pick with <strong>Use</strong> replaces the layout and keeps your style.</p>
    <div class="help-note">The fonts are ones already on people's computers - FreeITSM never downloads a font from another website, which would make every visitor's browser contact it. Where a computer does not have the font, it shows the nearest one it has.</div>
</div>

<!-- 4c. Menu -->
<div class="help-section" id="menu">
    <div class="help-section-header"><?php echo helpSectionNum('menu'); ?>
        <div>
            <h3>Menu</h3>
            <p>Your own names for the menu across the top of every portal page, and which items show.</p>
        </div>
    </div>
    <p>Different organisations use different words - <em>My calls</em> rather than <em>My tickets</em>, <em>Guides</em> rather than <em>Knowledge</em>. Type a name to use it; leave it empty and everyone sees the usual name in their own language. Untick <strong>Show in the menu</strong> to take an item off the menu. The home page is always there.</p>
    <div class="help-note"><strong>Hiding an item is not a permission.</strong> It takes the item off the menu; the page itself still decides who may open it, exactly as before. Items marked <em>only for some people</em> (a manager's tab, Training, My equipment...) appear only for the people they apply to, whatever you name them.</div>
</div>

<!-- 5. Companies -->
<div class="help-section" id="companies">
    <div class="help-section-header"><?php echo helpSectionNum('companies'); ?>
        <div>
            <h3>A design for each company</h3>
            <p>Only on a system with more than one company.</p>
        </div>
    </div>
    <p>Pick a company at the top to give it a design of its own - its own page and its own headings, for a company that is a different brand. <strong>Default</strong> is the design every company without its own sees. Which design a person sees comes from the company on their own record; nobody can choose another company's.</p>
    <p><strong>Remove</strong> deletes the design you are looking at: a company's people go back to the default, and removing the default goes back to the Appearance template.</p>
</div>

<?php require __DIR__ . '/_bottom.php'; ?>
