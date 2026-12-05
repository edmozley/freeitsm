<?php
/**
 * System Help - Delete records (GH #530).
 */
require __DIR__ . '/_init.php';
$helpSlug = 'delete-records';
require __DIR__ . '/_top.php';
?>

<!-- 1. Overview -->
<div class="help-section" id="overview">
    <div class="help-section-header"><?php echo helpSectionNum('overview'); ?>
        <div>
            <h3>What this page is for</h3>
            <p>Removing an <strong>asset</strong>, a <strong>person</strong> or an <strong>empty company</strong> that was made by mistake or while testing - without touching the database by hand. Administrators only.</p>
        </div>
    </div>
    <p>Choose the kind of record and type a name, email, tag or number. Picking a record shows <strong>everything that depends on it</strong> before anything happens: each place that names it, how many rows, and whether a delete removes those rows with it or keeps them and lets go of the record.</p>
</div>

<!-- 2. Retire or delete -->
<div class="help-section" id="retire">
    <div class="help-section-header"><?php echo helpSectionNum('retire'); ?>
        <div>
            <h3>Retire, or delete</h3>
        </div>
    </div>
    <ul>
        <li><strong>Retire</strong> is offered first where the record can be retired. An asset moves to the first status marked <em>retired</em>; a person is marked as left. Either way the record keeps its history, tickets and links. For anything real, this is the right choice.</li>
        <li><strong>Delete</strong> needs the record's name typed to confirm. What belongs to the record goes with it - an asset's history, its links to tickets, its holder; a person's email addresses and audit. Records that outlive it are kept and stop naming it - a ticket keeps its subject and loses the person who raised it.</li>
    </ul>
    <div class="help-note"><strong>A company is deleted only when it is empty.</strong> Its preview lists everything still in it - people, tickets, assets, articles and the rest - to be moved to another company or deleted first. Its own settings (mail domains, senders, categories, fields, who may work in it) go into the bin with it and come back with a Restore. <em>Retire</em> marks it inactive instead. The Default company cannot be deleted.</div>
    <div class="help-note">A person a directory source still imports cannot be deleted here: the next import would create them again. Switch that source's import off, or narrow it, under System &rarr; Authentication first. An asset an inventory source still reports can be deleted, with a warning, because its next run may create it again.</div>
</div>

<!-- 3. The bin -->
<div class="help-section" id="bin">
    <div class="help-section-header"><?php echo helpSectionNum('bin'); ?>
        <div>
            <h3>The bin, and Restore</h3>
        </div>
    </div>
    <p>A delete keeps a copy of the record and of every row it removed or changed in this tool's <strong>Bin</strong>, for the days set at the top of the Bin tab (<strong>30 days</strong> unless changed; 7, 30, 90 or 365). <strong>Restore</strong> puts it all back exactly as it was - the record with its own number, its history and links, and its name back on the records that kept going without it.</p>
    <p>A restore is refused, and says why, when something has changed since that would clash: another person now has the same email (often because they were imported again), another asset has the same service tag or asset tag, or a row made since takes the same place. Nothing is half-restored.</p>
    <p>After its days, the copy goes for good; the entry stays in the list as the record that the delete happened. Every retire, delete and restore is in the system log.</p>
</div>

<?php require __DIR__ . '/_bottom.php'; ?>
