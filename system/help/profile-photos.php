<?php
/**
 * System Help - Profile photos (discussion #545).
 * Says what the two ticks do, where photos come from, the one rule between hand-set and
 * directory photos, who may change one, and what happens when someone leaves.
 */
require __DIR__ . '/_init.php';

$helpSlug = 'profile-photos';
require __DIR__ . '/_top.php';
?>

<!-- 1. Overview -->
<div class="help-section" id="overview">
    <div class="help-section-header"><?php echo helpSectionNum('overview'); ?>
        <div>
            <h3>What this does</h3>
            <p>A small photo beside a person's or an analyst's name, where FreeITSM shows initials today: the person page in People, the Analysts list and its edit dialog, the requester on a ticket, and the account button at the top right of every page.</p>
        </div>
    </div>
    <p>Nothing changes until you tick <strong>Show profile photos</strong> under <strong>System -> Profile photos</strong>. Untick it again and every page is back to initials. The photos already stored are kept, so ticking it later brings them straight back.</p>
    <div class="help-note ok"><strong>Initials still show for anyone without a photo.</strong> Nobody is left with an empty circle.</div>
</div>

<!-- 2. The settings -->
<div class="help-section" id="settings">
    <div class="help-section-header"><?php echo helpSectionNum('settings'); ?>
        <div>
            <h3>The two ticks</h3>
            <p>Both are off on a new install and on an upgrade.</p>
        </div>
    </div>
    <div class="help-table"><table>
        <thead><tr><th>Setting</th><th>What it does</th><th>Default</th></tr></thead>
        <tbody>
            <tr><td><strong>Show profile photos</strong></td><td>Shows photos everywhere listed above. Off: initials only, and nobody can upload or remove a photo on the screens.</td><td>Off</td></tr>
            <tr><td><strong>Analysts may set their own photo</strong></td><td>Adds <strong>Your photo</strong> to <strong>Preferences -> My details</strong>. Off: only analysts with the permission below can change any photo, their own included.</td><td>Off</td></tr>
        </tbody>
    </table></div>
</div>

<!-- 3. Where photos come from -->
<div class="help-section" id="sources">
    <div class="help-section-header"><?php echo helpSectionNum('sources'); ?>
        <div>
            <h3>Where photos come from</h3>
            <p>Five ways, in two kinds.</p>
        </div>
    </div>
    <div class="help-table"><table>
        <thead><tr><th>Source</th><th>Where</th><th>Kind</th></tr></thead>
        <tbody>
            <tr><td>Uploaded by an analyst</td><td>The camera button on the photo on a person's page (People) or in an analyst's edit dialog (System -> Analysts)</td><td>By hand</td></tr>
            <tr><td>Set by the analyst</td><td>Preferences -> My details -> Your photo</td><td>By hand</td></tr>
            <tr><td>The REST API</td><td><code>PUT /users/{id}/photo</code> and <code>PUT /analysts/{id}/photo</code>, for an HR system</td><td>By hand</td></tr>
            <tr><td>Microsoft 365</td><td>Tick <strong>Import profile photos</strong> on the Microsoft Entra connection's Importing tab (System -> Authentication)</td><td>Directory</td></tr>
            <tr><td>Active Directory / LDAP</td><td>Tick <strong>Import profile photos</strong> on the connection's Importing tab. It reads <code>thumbnailPhoto</code>, or <code>jpegPhoto</code> when there is no thumbnail.</td><td>Directory</td></tr>
        </tbody>
    </table></div>
    <div class="help-note warn"><strong>The one rule: a photo set by hand always wins.</strong> A directory import never replaces or removes a photo somebody uploaded. It only replaces a photo it brought in itself, or fills in someone who has none. To go back to the directory's photo, remove the hand-set one: the next import brings the directory's in.</div>
    <p>A directory import brings photos with each <strong>live</strong> run, never a preview. An unchanged photo is not downloaded again: Microsoft 365 gives each photo a fingerprint, and for Active Directory FreeITSM keeps its own. When the directory no longer has a photo for someone, the photo it brought goes too.</p>
    <p>For Microsoft 365 the app registration needs <strong>User.Read.All</strong>, which the people import already uses. <strong>ProfilePhoto.Read.All</strong> also works. If the app may not read photos, the run says so in its message and stops trying photos for that run, so it does not make a refused call per person.</p>
    <h4>Analysts and their person</h4>
    <p>An analyst and their person in People are two records, so a directory import fills the person's photo, not the analyst's. <strong>An analyst with no photo of their own shows the photo of the person with the same email address</strong>, wherever it came from. Nothing is copied: give the analyst their own photo and it wins, and removing it brings the person's back.</p>
    <h4>In the ticket conversation</h4>
    <p>On a ticket, each note's author and each message's sender has a small photo beside their name: the analyst who wrote or sent it, or for a received message the person in People with that email address. Someone with no photo shows their initials in a grey circle. Three switches must all agree: photos shown here, <strong>Photos in the ticket conversation</strong> in <strong>Tickets -&gt; Settings -&gt; General</strong> for the whole team (on by default), and each analyst's own <strong>Show photos beside notes and messages</strong> in <strong>Preferences -&gt; Display</strong>, for anyone who prefers a plainer look.</p>
    <p><strong>Use my Microsoft 365 photo:</strong> an analyst who signed in with Microsoft sees this button under <strong>Preferences -&gt; My details -&gt; Your photo</strong>. It copies the photo from their Microsoft 365 account and keeps it as their own, so no import replaces it; they press it again after changing the photo there. It shows wherever <strong>Your photo</strong> does, and needs the same <strong>User.Read.All</strong> permission and client secret as the import.</p>
</div>

<!-- 4. The picture -->
<div class="help-section" id="picture">
    <div class="help-section-header"><?php echo helpSectionNum('picture'); ?>
        <div>
            <h3>What picture works</h3>
        </div>
    </div>
    <ul>
        <li><strong>JPEG, PNG or WebP</strong>, at most 5 MB, at least 96 by 96 pixels. A directory's picture may be as small as 48 pixels, since Active Directory thumbnails often are.</li>
        <li>It is <strong>cut to a square from the middle</strong>, so a head-and-shoulders picture works best. A phone picture taken sideways is turned upright first.</li>
        <li>FreeITSM keeps two small copies, 96 and 32 pixels, and throws the original away. A photo takes a few kilobytes in the database.</li>
    </ul>
</div>

<!-- 5. Who may change a photo -->
<div class="help-section" id="who">
    <div class="help-section-header"><?php echo helpSectionNum('who'); ?>
        <div>
            <h3>Who may change a photo</h3>
        </div>
    </div>
    <ul>
        <li><strong>Someone else's photo</strong> (a person's or another analyst's): the Tickets permission <em>"Upload and remove other people's and analysts' profile photos"</em>, under <strong>Tickets -> Settings -> Permissions</strong>. Administrators always have it. For a person, the analyst must also be able to see them (their company).</li>
        <li><strong>Their own photo</strong>: any analyst, once <strong>Analysts may set their own photo</strong> is ticked.</li>
        <li><strong>The REST API</strong>: a key with the <em>Profile photos</em> permission, whose analyst follows the same two rules. The API also works while photos are not shown, so an HR system can load everybody's photo before you switch the display on.</li>
    </ul>
    <p>Who can <strong>see</strong> a photo is the same as who can see the person: an analyst who can open their page sees their photo. Analysts see each other's.</p>
</div>

<!-- 6. When someone leaves -->
<div class="help-section" id="leavers">
    <div class="help-section-header"><?php echo helpSectionNum('leavers'); ?>
        <div>
            <h3>When someone leaves</h3>
        </div>
    </div>
    <p>A photo is personal data, so it goes with the person:</p>
    <ul>
        <li><strong>Deleting a person</strong> deletes their photo.</li>
        <li><strong>Merging two people</strong> keeps the photo of the person kept. If only the duplicate had one, it moves across.</li>
        <li><strong>Anonymising or deleting an analyst</strong> deletes their photo. Who uploaded somebody else's photo is kept, like any other audit line.</li>
        <li>A person <strong>marked as left</strong> by a directory import keeps their photo until the directory drops it or you remove it, like the rest of their details.</li>
    </ul>
</div>

<?php require __DIR__ . '/_bottom.php'; ?>
