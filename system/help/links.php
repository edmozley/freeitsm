<?php
/**
 * System Help - Links (GH #591): the app launcher's Links tab.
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
        <div class="help-step"><div class="help-step-num">3</div><div><strong>Icon</strong> - one of about 30 drawn in the same style as the module icons: a padlock, a key, a cloud, a monitor for remote access, a pulse line for monitoring and so on. The first box uses the name's first letter instead.</div></div>
        <div class="help-step"><div class="help-step-num">4</div><div><strong>Tile colour</strong> - one of twelve, each made to work in light and dark mode.</div></div>
    </div>
    <p>Use the arrows to put the links in the order you want; the launcher shows them in that order. <strong>Edit</strong> changes or deletes one.</p>
</div>

<!-- 3. Who sees a link -->
<div class="help-section" id="who">
    <div class="help-section-header"><?php echo helpSectionNum('who'); ?>
        <div>
            <h3>Who sees a link</h3>
            <p>By default everyone sees every link. Tick roles under <strong>Only for these roles</strong> and the link shows only to people who hold one of them - directly, or through a team - so a tenant admin portal shows only for the people who use it. Administrators always see every link, as they look after them.</p>
        </div>
    </div>
    <p><strong>Per company.</strong> On an install with several companies, each company has its own links: the page shows the links of the company chosen in the company switcher, and each person sees the links of the company they are working in.</p>
</div>

<!-- 4. Good to know -->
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
