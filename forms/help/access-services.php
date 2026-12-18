<?php
/** Forms help - access services: an approved request adds the person to a group (GH #505). */
$helpTopic = 'access-services';
require __DIR__ . '/_top.php';
?>

<?php helpSection('what', 'What an access service is',
    'Something people can have access to, with an owner and the group whose members have it.'); ?>
    <p>"Access to the finance share", "SAP - read only", "Remote access". Each access service has an <strong>owner</strong>, an optional <strong>deputy</strong>, and the <strong>group</strong> (or groups) whose members have the access.</p>
    <p>Today somebody asks for access, the request is approved, and then an analyst opens Entra ID or Active Directory and adds the person to a group by hand. With an access service, approving the request does that last step - and FreeITSM keeps a record of who has which access, since when and why.</p>
    <div class="help-note">
        <strong>Access services now have their own module.</strong> They used to be a tab on Forms -> Settings; they are now in the <strong>Access</strong> module (<a href="../../access/">Access -> Services</a>), with nothing lost - the same services, members and history. This page still explains them in full, and giving access from a catalogue item stays in Forms.
    </div>
    <div class="help-note">
        <strong>Nothing happens until you set it up.</strong> No group is changed until a catalogue item gives a service, and FreeITSM never writes to Entra ID until an administrator turns <em>Directory writes</em> on for the connection.
    </div>
<?php helpSectionEnd(); ?>

<?php helpSection('setup', 'Setting one up',
    'Access -> Services.'); ?>
    <p>Press <strong>New</strong> and give the service:</p>
    <ul>
        <li><strong>Name</strong> and <strong>Description</strong> - what people will recognise.</li>
        <li><strong>Owner</strong> - a person or a people group (anyone in the group counts as the owner), or <em>Nobody yet</em>. The owner does not need a service desk account: they decide on the portal.</li>
        <li><strong>Give it without approval</strong> - off by default. On, a catalogue item that asks for no approval gives the service as soon as somebody asks.</li>
        <li><strong>Deputy</strong> - a person who stands in for the owner, the same way a cost centre's deputy does. Whether the deputy decides any time or only as cover is the setting under <strong>Forms -> Settings -> Approvals</strong>.</li>
        <li><strong>Groups</strong> - the group whose members have the access, and <strong>how it is changed</strong> (below). Most services have one. Press <strong>Add</strong> when the access means two groups, an application and its VPN, say: a person is added to every group, and taken out of every group.</li>
    </ul>
    <p>The owner, deputy and members of a service must all belong to the service's company. A service with no owner who can decide, and no deputy, shows <strong>Needs an owner</strong> on the list.</p>
    <p>Switch <strong>Active</strong> off to retire a service. It keeps its history, nobody can be given it, and it is no longer compared with the directory. Only a service that has never given anybody access can be deleted.</p>
<?php helpSectionEnd(); ?>

<?php helpSection('how', 'How a group is changed',
    'Each group says how FreeITSM changes its membership.'); ?>
    <ul>
        <li><strong>Entra ID</strong> - FreeITSM adds and removes people itself, through Microsoft Graph. Choose the group from the ones the Entra import brought in (System -> Authentication -> the Entra connection -> <em>Groups</em>).</li>
        <li><strong>Active Directory</strong> - FreeITSM adds and removes people itself, in on-premises AD over LDAPS or StartTLS. Choose the group from the ones the AD connection imported (System -> Authentication -> the LDAP connection -> <em>Groups &amp; access</em> -> <em>Import groups</em>). A group synced to Entra follows on the next sync - so this is the way for every synced group.</li>
        <li><strong>Workflow</strong> - for any other system (Okta, Google Workspace, an in-house script). FreeITSM fires the workflow trigger <em>Access change approved</em> with the person, the group and the change's number; a workflow sends it on - with <em>Send a webhook</em>, say - and the other system reports back through the REST API, <code>POST /access-changes/{id}/result</code> with <code>done</code> or <code>failed</code>. Until then the change shows as waiting. With no active workflow on that trigger the change fails at once, saying so.</li>
        <li><strong>By hand</strong> - FreeITSM makes a task for the team you choose, "Add Ana Silva to SG-Finance-Share", and records the change when the task is done. For a group in a system FreeITSM cannot change, or one you would rather change yourselves. Choose the imported group if there is one, so FreeITSM still follows its members, or say in words what people are added to.</li>
    </ul>
    <p>You can move a group from one way to another at any time - from <em>By hand</em> to <em>Active Directory</em>, say; nothing changes for the people who use the service.</p>
    <div class="help-note">
        <strong>Two kinds of Entra group cannot be changed through Microsoft Graph,</strong> and the editor says so when you pick one: a group synced from on-premises Active Directory (change it in AD), and a group that can be assigned Entra roles. Use <em>Active Directory</em> for a synced group, and <em>By hand</em> for a role-assignable one.
    </div>
<?php helpSectionEnd(); ?>

<?php helpSection('ad', 'Turning on Active Directory',
    'Once, by an administrator, for each AD connection.'); ?>
    <ol>
        <li>Make sure the connection is <strong>encrypted</strong> - LDAPS or StartTLS on its <em>Connection</em> tab. FreeITSM never sends a membership change in clear text.</li>
        <li>In Active Directory, give the account FreeITSM writes with <strong>Write Members</strong> on the groups (or the OU that holds them) - delegated, nothing more. It can be the connection's service account, or a separate one so the import's stays read-only.</li>
        <li>In FreeITSM, open <strong>System -> Authentication</strong>, the LDAP connection, then <strong>Groups &amp; access</strong>. Tick <strong>Import groups</strong> (with a filter if you only want some), tick <strong>Change group membership</strong>, fill in the write account if you use one, and <strong>Save</strong>.</li>
        <li>Run the connection's import (<em>Importing people</em> -> Run now). The groups arrive with their members, matched to the people it imported - and the access services are compared with them, as after an Entra import.</li>
    </ol>
    <div class="help-note">A person can only be added if the same connection imported them: FreeITSM needs their place in the directory. Someone imported from elsewhere gets a failed change saying so.</div>
<?php helpSectionEnd(); ?>

<?php helpSection('writes', 'Turning on Directory writes',
    'Once, by an administrator, for each Entra connection.'); ?>
    <p>Adding people to groups needs the Microsoft Graph application permission <code>GroupMember.ReadWrite.All</code>, which can change almost any group in the tenant. So it goes on a <strong>separate app registration</strong>, used for nothing else - not the one people sign in with, nor the one the import reads with. FreeITSM refuses the same client id for both.</p>
    <ol>
        <li>In the Microsoft Entra admin centre, create an app registration, add the application permission <code>GroupMember.ReadWrite.All</code>, press <strong>Grant admin consent</strong>, and add a client secret.</li>
        <li>In FreeITSM, open <strong>System -> Authentication</strong>, the Entra connection, then the <strong>Directory writes</strong> tab.</li>
        <li>Tick <strong>Change group membership for access services</strong>, type the app's client id and secret, and press <strong>Test connection</strong>. Test signs in as the app and reads its permissions; it changes nothing.</li>
        <li>Press <strong>Save</strong>.</li>
    </ol>
    <p>FreeITSM only ever changes the groups chosen on an access service, whatever the permission would allow.</p>
<?php helpSectionEnd(); ?>

<?php helpSection('item', 'Giving access from a catalogue item',
    'Approval adds the person who asked.'); ?>
    <p>In the form designer, open <strong>What happens next</strong> and, under <strong>When approved</strong>, choose the service in <strong>Give access to</strong>. When a request for that item is approved, the person who asked is added to the service's groups. The request and the item are on the record against their access.</p>
    <ul>
        <li><strong>An item that asks for no approval</strong> gives the access straight away only when the service has <strong>Give it without approval</strong> ticked - for something anyone may have, like a free subscription. It is off by default, so access then only ever follows an approval. If every approval step is skipped by its <em>Only when</em>, the request is approved at once and the access is given.</li>
        <li>The service is fixed on the request when it is made, like the price: changing the item later does not change what an approval gives.</li>
        <li>A failed add never undoes the approval. The decision was right; the directory said no. See <a href="#failures">When a change fails</a>.</li>
    </ul>
    <p><strong>The access service's owner as an approver.</strong> In the item's approval steps, or a chain, <strong>Who decides</strong> can be <strong>The access service's owner</strong>. The owner (or anyone in the owner group) decides on the portal's <strong>Approvals</strong> page - their portal home page says when something is waiting, with a <strong>Review</strong> link - and the deputy stands in - exactly as for a cost centre's owner. Nobody decides their own request: if the owner asked, the deputy decides. So "the manager says they need it, then the owner agrees" is two steps.</p>
    <p><strong>The access service's approvers</strong> <em>(GH #574)</em>. Name a service's <strong>Access approvers</strong> on its Details - the board for a finance application, say - and choose <strong>The access service's approvers</strong> in an approval step. Any one of them decides on the portal; they see the request and nothing else, never decide a request they made or that is for them, and the service's deputy covers when none of them can.</p>
    <p><strong>Access for somebody else</strong> <em>(GH #572)</em>. A head of department asking for a member of staff: add a <strong>Lookup</strong> question with the source <strong>People</strong> (<em>Member of staff</em>), tick <strong>Chosen people groups can use this on the portal</strong> and the group that may ask, and mark it <strong>Required</strong>. Then, beside <strong>Give access to</strong>, set <strong>To</strong> to <em>The person chosen in "Member of staff"</em>. Approval gives the access to that person, not to the one who asked. The person chosen must belong to the service's company - somebody from another company, or who has left, is refused when the request is sent. Neither the person asking nor the person it is for decides any step. A manager step can be <strong>The manager - Of the person the access is for</strong>; if that manager is the one asking, nobody can decide it and it goes to its fallback. The person it is for is told on their portal bell once the access is given, and <strong>My access</strong> says who asked for it.</p>
<?php helpSectionEnd(); ?>

<?php helpSection('members', 'Who has it - the service\'s page',
    'Open a service from Access -> Services: its name, the people icon or its Members count.'); ?>
    <p><strong>Who has it</strong> lists everybody with the access: since when (blank until the access has actually been given), and why - a request (<strong>Request #...</strong>, a link that opens the request, with who approved it), an analyst who added them, or <strong>Found in the directory</strong>. The state says where things are: <em>Has access</em>, <em>Being added</em>, <em>Being removed</em>, or <em>Failed - not added / not removed</em>.</p>
    <p><strong>Add</strong> gives somebody the access straight away, recorded as added by you. <strong>Remove</strong> asks why, keeps the reason with your name, and takes them out of every group. Their spell of access stays under <strong>Who had it before</strong>, so "who had the finance share in March?" always has an answer.</p>
    <p><strong>Changes</strong> lists every change FreeITSM made or tried to make, newest first, with what happened - and, when Microsoft refused, its own reply.</p>
    <ul>
        <li><strong>Retry</strong> tries a failed change again.</li>
        <li><strong>Done</strong> records a change as made when it was made another way (in the Entra portal, say). Your name goes on it.</li>
        <li><strong>Cancel</strong> drops a waiting or failed change; the person's access stays as it was before it.</li>
    </ul>
    <p>A <em>By hand</em> change waits on its task: marking the task done finishes it. Closing the task any other way (Cancelled) is a failed change, so it is never left waiting.</p>
<?php helpSectionEnd(); ?>

<?php helpSection('directory', 'Compared with the directory',
    'The directory stays the truth about who is in a group.'); ?>
    <p>After each Entra import, every service that follows an imported group is compared with the group's members:</p>
    <ul>
        <li>Somebody in the group whom FreeITSM did not add is recorded as <strong>Found in the directory</strong> - added in Entra directly, or before the service existed. They are shown, never removed by FreeITSM on its own.</li>
        <li>Somebody FreeITSM recorded as having access who is no longer in the group is marked <strong>Removed in the directory</strong>.</li>
    </ul>
    <p>A service that follows two groups counts a person as having it only when they are in both. The import's run history says how many of each it found.</p>
<?php helpSectionEnd(); ?>

<?php helpSection('failures', 'When a change fails',
    'Never silent.'); ?>
    <p>A change that fails - writes switched off, a person the import never brought in, a group Microsoft will not change, a refused permission - is:</p>
    <ul>
        <li>a <strong>Failed</strong> row in the service's <strong>Changes</strong>, with the reason and the directory's own words;</li>
        <li>a <strong>bell notification</strong> for everybody who manages access services, and for the analyst who made the change (Preferences -> Notifications: <em>Adding somebody to a group, or taking them out, fails</em>);</li>
        <li>counted on <strong>Watchtower</strong>'s Workflows card for 24 hours.</li>
    </ul>
    <p>Fix the cause, then press <strong>Retry</strong>.</p>
<?php helpSectionEnd(); ?>

<?php helpSection('who', 'Who can manage access services',
    'Its own permission.'); ?>
    <p>The <strong>Access</strong> module (System -> Modules), and <strong>Manage access services and who has them</strong> (System -> Roles, under Access), for the services list, a service&rsquo;s pageow, and adding and removing people. Anyone who had it under Forms - or the Forms settings umbrella - was given it when Database Verification ran after the upgrade. Choosing a service in <em>Give access to</em> is part of designing a form.</p>
<?php helpSectionEnd(); ?>

<?php helpSection('portal', 'On the portal: My access and Services I own',
    'People manage their own access, and owners theirs, without an analyst account.'); ?>
    <ul>
        <li><strong>My access</strong> lists what a person has been given, since when and why. <strong>Remove</strong> gives it up the way the service says under <em>Giving it up</em>: straight away, after the owner approves, or through a catalogue item's approval steps. The tab only appears for somebody who has access.</li>
        <li><strong>Services I own</strong> is for the owner, the deputy, or anyone in the owning people group: each service's members, the requests waiting for them (<strong>Approve</strong> / <strong>Reject</strong>), <strong>Add</strong> a person from the service's company, and <strong>Remove</strong> with a reason.</li>
        <li><strong>Keep at least</strong> is never broken: a giving-up that would go below it goes to the owner, and the owner cannot remove the last members it keeps.</li>
        <li><strong>When the owner adds or removes someone</strong> it happens straight away - or, if the service needs a second approval, it waits for the owner's line manager, who approves it under <em>Waiting for you</em> on their own My access. An owner with no manager on record is told so; nothing waits for nobody.</li>
    </ul>
    <p>Every change still goes through the service's groups exactly as an approved request does - Entra, Active Directory, a workflow or by hand - and is on the service's page, under Changes.</p>
<?php helpSectionEnd(); ?>

<?php helpSection('next', 'Coming next',
    'Built in stages.'); ?>
    <p>All three stages are built, and access services now have their own module. Next: <strong>access reviews</strong>, where each owner confirms on a schedule who still needs access (wiki <em>Access-Module-Design</em>). Later, when wanted: time-limited access. The portal pages: <strong>My access</strong>, where people see what they have and ask for it to be removed, and <strong>Services I own</strong>, where owners see the members and add or remove people. Each service already stores who approves a removal (by default the owner), a <em>keep at least</em> number of members, and whether the owner's own changes need a second approval; those pages will use them. The design is on the wiki: <em>Access-Services-Design</em>.</p>
<?php helpSectionEnd(); ?>

<?php require __DIR__ . '/_bottom.php'; ?>
