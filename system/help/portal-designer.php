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
            <tr><td><strong>Heading</strong></td><td>every block with one</td><td>Your own words for its heading - "Your calls" instead of "Recent tickets". Left empty, everyone sees the usual heading in their own language. Up to 60 characters.</td></tr>
            <tr><td><strong>How many to show</strong></td><td>Recent tickets, Your requests</td><td>All (ten tickets at most), or a number</td></tr>
            <tr><td><strong>Show more</strong></td><td>Recent tickets, Your requests</td><td>A link to all their tickets, or a button that shows the rest of their requests</td></tr>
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
