<?php
/**
 * System Help - Links (GH #591): the app launcher's Links tab.
 * Discussion #599: Ctrl+K, descriptions, groups, and links on the self-service portal.
 */
require __DIR__ . '/_init.php';
$helpSlug = 'links';
require __DIR__ . '/_top.php';
?>

<!-- 1. Overview -->
<div class="help-section" id="overview">
    <div class="help-section-header"><?php echo helpSectionNum('overview'); ?>
        <div>
            <h3>The other tools, in the app launcher</h3>
            <p>Your team uses more than FreeITSM every day - a password manager, tenant admin portals, remote access, network monitoring. <strong>System &rarr; Links</strong> puts them in the app launcher (the grid of squares at the top left), on a <strong>Links</strong> tab of their own beside <strong>Modules</strong> and <strong>Recent</strong>, so FreeITSM becomes the one place to start from and nobody mistakes a tool for a module.</p>
        </div>
    </div>
    <p>The same links come up in <strong>Ctrl+K</strong> (the command palette): type a few letters of a link's name, its description or its group and press Enter to open it.</p>
    <div class="help-note">Until you add the first link, nothing changes: the app launcher has no Links tab.</div>
</div>

<!-- 2. Adding a link -->
<div class="help-section" id="adding">
    <div class="help-section-header"><?php echo helpSectionNum('adding'); ?>
        <div>
            <h3>Adding a link</h3>
            <p>Choose <strong>Add</strong> and give:</p>
        </div>
    </div>
    <div class="help-steps">
        <div class="help-step"><div class="help-step-num">1</div><div><strong>Name</strong> - what the team calls it, shown under the tile.</div></div>
        <div class="help-step"><div class="help-step-num">2</div><div><strong>Web address</strong> - starting with <code>https://</code> (or <code>http://</code>). Links always open in a new tab.</div></div>
        <div class="help-step"><div class="help-step-num">3</div><div><strong>Description</strong> (optional) - a few words on what it is for. It shows when you point at the tile, under the name on the portal, and Ctrl+K searches it.</div></div>
        <div class="help-step"><div class="help-step-num">4</div><div><strong>Icon</strong> - one of about 30 drawn in the same style as the module icons: a padlock, a key, a cloud, a monitor for remote access, a pulse line for monitoring and so on. The first box uses the name's first letter instead.</div></div>
        <div class="help-step"><div class="help-step-num">5</div><div><strong>Tile colour</strong> - one of twelve, each made to work in light and dark mode.</div></div>
    </div>
    <p>Use the arrows to put the links in the order you want; the launcher shows them in that order. <strong>Edit</strong> changes or deletes one.</p>
</div>

<!-- 3. Groups -->
<div class="help-section" id="groups">
    <div class="help-section-header"><?php echo helpSectionNum('groups'); ?>
        <div>
            <h3>Groups</h3>
            <p>Once you have more than a handful of links, <strong>Add group</strong> sorts them under headings - <em>Admin tools</em>, <em>HR systems</em>, <em>Suppliers</em>. Pick the group in the link's <strong>Group</strong> box. The arrows on a group's heading move the whole group; the arrows on a link move it within its group.</p>
        </div>
    </div>
    <p>Links in no group come first, with no heading. Deleting a group keeps its links - they simply move to the top, ungrouped. With more than twelve links the app launcher's Links tab gains a search box.</p>
</div>

<!-- 4. Who sees a link -->
<div class="help-section" id="who">
    <div class="help-section-header"><?php echo helpSectionNum('who'); ?>
        <div>
            <h3>Who sees a link</h3>
            <p>By default everyone sees every link. Tick roles under <strong>Only for these roles</strong> and the link shows only to people who hold one of them - directly, or through a team - so a tenant admin portal shows only for the people who use it. Administrators always see every link, as they look after them.</p>
        </div>
    </div>
    <p><strong>Per company.</strong> On an install with several companies, each company has its own links: the page shows the links of the company chosen in the company switcher, and each person sees the links of the company they are working in.</p>
</div>

<!-- 5. On the portal -->
<div class="help-section" id="portal">
    <div class="help-section-header"><?php echo helpSectionNum('portal'); ?>
        <div>
            <h3>On the self-service portal</h3>
            <p>Some links are for everyone, not just the IT team - payslips, holiday booking, the staff handbook. <strong>Who it is for</strong> decides where a link goes:</p>
        </div>
    </div>
    <ul>
        <li><strong>App launcher</strong> - the IT team only (the default, and how every link worked before).</li>
        <li><strong>Self-service portal</strong> - only people on the portal. The IT team does not see it in the launcher.</li>
        <li><strong>Both</strong>.</li>
    </ul>
    <p>A portal link can be narrowed to <strong>locations</strong> and <strong>departments</strong>. A location includes everywhere inside it, so ticking a site reaches every building and floor under it. Departments are the ones your people already have on their records. Tick both and a person must match both; tick neither and everyone in the company sees it. Roles only apply to the app launcher.</p>
    <p>On the portal the links appear under <strong>Links</strong> in the menu, which only shows for someone with at least one link. You can also put a <strong>Links</strong> block on the portal home page with the Portal designer (<strong>System &rarr; Portal designer</strong>): it shows the first few of that person's links, with <strong>All links</strong> beside the heading.</p>
    <div class="help-note">A person with no company on their record sees the Default company's links. Location and department come from the person's record, so a link for "Sales" reaches nobody until people have Sales as their department.</div>
</div>

<!-- 6. Good to know -->
<div class="help-section" id="notes">
    <div class="help-section-header"><?php echo helpSectionNum('notes'); ?>
        <div>
            <h3>Good to know</h3>
        </div>
    </div>
    <ul>
        <li><strong>No uploaded logos.</strong> Every logo is a different shape and style, and an uploaded image can carry a script - so the icons are a fixed set drawn to match the modules.</li>
        <li><strong>No icons fetched from the sites.</strong> FreeITSM does not call out to other websites on its own, so it never fetches a site's icon for you.</li>
        <li>A link is just a link: it gives nobody access to the tool. People still sign in to each tool as they always do.</li>
    </ul>
</div>

<?php require __DIR__ . '/_bottom.php'; ?>
