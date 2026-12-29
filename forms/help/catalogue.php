<?php
/** Forms help - a catalogue item's card: picture, short description and price, Your requests and cancelling (GH #348, PR #349). */
$helpTopic = 'catalogue';
require __DIR__ . '/_top.php';
?>

<?php helpSection('card', 'What the card shows',
    'The form editor\'s <strong>Catalogue</strong> tab sets how an item looks in the portal catalogue.'); ?>
    <p>Open a form and choose the <strong>Catalogue</strong> tab, beside Fields, Preview and What happens next. It sets three things - a picture, a short description and a price - and draws the card beside them as the portal will show it. They are saved by the form's own <strong>Save</strong>.</p>
    <p>In the portal the card shows the picture on top, then the title, the short description and the price. The item's own page shows the price under its title. The forms list shows the price as a pill on the form's row.</p>
    <div class="help-note">
        <strong>Leave the tab empty and nothing changes.</strong> An item with no picture, short description or price shows the title and description, as it always did.
    </div>
    <p>The card is only seen once the form is in the catalogue (the globe on the forms list). If the tab says Database Verification is needed, run <strong>System &rarr; Database Verification</strong> first.</p>
<?php helpSectionEnd(); ?>

<?php helpSection('picture', 'The picture',
    'One picture, shown across the top of the card.'); ?>
    <p>Drag a picture onto the zone, paste one, or click to choose a file. Wide pictures work best (16:9). PNG, JPG, GIF or WebP, up to 4 MB - the same rules as a picture placed on a form. A new form must be saved once before it can have a picture.</p>
    <p>The picture is shown only to the people who can see the item in the catalogue, and to staff with access to Forms. Editing the form keeps it.</p>
<?php helpSectionEnd(); ?>

<?php helpSection('price', 'The price',
    'Optional, one-off or a month.'); ?>
    <p>Leave the price empty for no price; <strong>0</strong> shows as <em>Free</em>. Choose <strong>One-off</strong> or <strong>A month</strong>. The price is in the install's currency (System &rarr; Currencies) unless you change it with <strong>Change</strong>, which lists your favourite currencies first, then every other.</p>
    <p><strong>Each request keeps the price it was made at.</strong> Changing the price later does not change requests already made - the approver, the requester and the ticket an approval raises all see the price that was asked for. A member of staff filling the form in on the Forms page is not buying anything, so their submission keeps no price.</p>
<?php helpSectionEnd(); ?>

<?php helpSection('items', 'Many items, one form',
    'A "27-inch monitor", a "Notebook" and a "Docking station" that all open the same Hardware request form.'); ?>
    <p>When several things are requested with the same questions, make one form and add the things as <strong>catalogue items</strong> on <strong>Forms &rarr; Catalogue items</strong>. Each item has its own <strong>name</strong>, <strong>picture</strong>, <strong>short description</strong> and <strong>price</strong>, and opens the form you choose. Change a question once on the form and every item using it changes too.</p>
    <p><strong>Fill a question with the item's name</strong> - choose one of the form's text questions (such as <em>What do you need?</em>) and the portal fills it with the item's name and makes it read-only, so the answers make sense on their own. The question is remembered by its label, so it carries on working when the form is edited. If the form's question is renamed or removed, the list says the question is no longer on the form, and the item still works, with nothing filled.</p>
    <p><strong>Fill a question with the item's price</strong> - choose one of the form's number or text questions (such as <em>Unit price</em>) and the portal fills it with the item's price, read-only, so the request shows what each one costs. It is remembered by its label, like the name, and set again by the server when the request is sent. To work out a total - the price times <em>How many?</em> - add a <strong>Calculated total</strong> to the form with the line <strong>The price of the catalogue item chosen</strong>: the server works it out from the item the person picked, so a total cannot be typed in, and an approval step with a threshold sees the real amount.</p>
    <p><strong>Approvals and where the ticket goes come from the form.</strong> An item has no approval steps or routing of its own - one form, one set of rules. The request and its ticket carry the item's name, and the item's price is kept on the request in the same way as a form's.</p>
    <p><strong>Who may request it.</strong> With no group ticked, anyone who may use the form sees the item. Tick groups (people groups, or groups imported from your directory) to offer the item to their members only - they must still be allowed the form itself. The form does not need its own globe on the forms list for its items to show.</p>
    <p><strong>The form's own card.</strong> Once a form has an item that is offered, the portal shows the items and not the form. Tick <strong>Show the form itself too</strong> under <em>Forms your items use</em> to show both - for example a <em>Something else</em> card. Untick <strong>Offered in the catalogue</strong> on an item to hide it without deleting it.</p>
    <p>A link straight to an item is the catalogue address with <code>?item=</code> and the item's number. An item's request has no <em>Save draft</em> button.</p>
    <div class="help-note">
        <strong>Before Database Verification.</strong> The Catalogue items page asks for <strong>System &rarr; Database Verification</strong> to be run first, and the portal carries on showing forms exactly as before.
    </div>
<?php helpSectionEnd(); ?>

<?php helpSection('route', 'Where the ticket goes',
    'The right queue as soon as a request is approved.'); ?>
    <p>Under <strong>When a request is approved, its ticket goes to</strong>, choose the <strong>Team</strong>, the <strong>Analyst</strong> and the <strong>Ticket type</strong> for the ticket an approval raises - a monitor to Desktop Support, a licence to the person who buys licences. Leave them as <em>Nobody</em> and <em>Decided by the ticket type rules</em> and the ticket is raised as before. Each is optional: a team without an analyst puts the ticket in that team's queue for whoever picks it up.</p>
    <p>It applies to items that ask for approval and raise their ticket the built-in way. If the form's <strong>What happens next &rarr; When approved</strong> list raises the ticket itself, that list decides - set the team there instead.</p>
    <p>A team or analyst made inactive later is skipped when the ticket is raised, so a request is never stuck on an old setting. A ticket type that belongs to one company is only used for requesters of that company. Editing the form keeps the choices.</p>
<?php helpSectionEnd(); ?>

<?php helpSection('questions', 'An item with no questions',
    'Some things are just requested - a mouse, a licence.'); ?>
    <p>A form normally needs at least one question before it can be saved. A catalogue item - one with a price, a picture or a short description - may have none: requesting it is the whole request. The portal shows no <em>Save draft</em> button for it, and its ticket has no empty table of answers.</p>
<?php helpSectionEnd(); ?>

<?php helpSection('sections', 'Sections and order in the catalogue',
    'Group the portal catalogue - Access & Permissions, Hardware, Software - in your order.'); ?>
    <p>As the catalogue grows, put related requests together. <strong>Forms &rarr; Settings &rarr; Catalogue categories</strong> holds the sections: <strong>Add</strong> one, and use the arrows to set their order. Then put each request in one - a form on its <strong>Catalogue</strong> tab (<em>Category on the portal</em>, and its <em>Place in its section</em>), a catalogue item in its dialog (its <em>Category on the portal</em>, with the <em>Order</em> it already had).</p>
    <p>The portal then shows a heading per category, in your order, and inside each the requests by their place and then by name. Anything not in a category comes last, under <em>Other</em>.</p>
    <p><strong>Nothing changes until you use it.</strong> With no category in use holding something on the portal, the catalogue is the one alphabetical list it always was. A category is never deleted: untick <em>In use</em> and its requests move to <em>Other</em> - they keep it, so ticking it again puts everything back. A section only ever arranges what a person may already see - who can request a form is still decided by the form.</p>
    <p>Needs the <strong>Arrange the portal catalogue in categories</strong> permission to change the categories (System &rarr; Roles); choosing a form's or item's category is part of designing it.</p>
<?php helpSectionEnd(); ?>

<?php helpSection('requests', 'Your requests, and cancelling',
    'What the requester sees on their portal dashboard.'); ?>
    <p><strong>Your requests</strong> lists every catalogue request the person has made, not only those waiting for approval: <em>Awaiting approval</em>, <em>Approved</em> (with a link to its ticket), <em>Declined</em>, <em>Sent</em> (no approval needed) and <em>Cancelled</em>. Forms filled in on a ticket or in a task are not listed.</p>
    <p><strong>A request waiting for approval can be cancelled</strong> by the person who made it - asked for by mistake, or no longer needed. They must give a reason, and the approver sees it. The request is kept, marked <em>Cancelled by the requester</em>, never deleted; it leaves the approvals inbox and can no longer be approved or rejected.</p>
    <p>A request that has been decided, or was sent with no approval, has no Cancel - it is already with the service desk, so the ticket is the place to say so.</p>
    <div class="help-note">
        <strong>Telling the approver.</strong> A cancel fires the workflow trigger <code>catalogue_request.cancelled</code>, with the reason as <code>{{request.reason}}</code> and who was to approve it. Build a workflow on it to email them.
    </div>
<?php helpSectionEnd(); ?>

<?php require __DIR__ . '/_bottom.php'; ?>
