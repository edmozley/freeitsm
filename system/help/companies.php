<?php
/**
 * System Help — Companies (multi-tenancy).
 */
require __DIR__ . '/_init.php';
$helpSlug = 'companies';
require __DIR__ . '/_top.php';
?>
<!-- 1. Overview -->
<div class="help-section" id="overview">
    <div class="help-section-header"><?php echo helpSectionNum('overview'); ?>
        <div>
            <h3>What Companies is for</h3>
            <p>A <strong>company</strong> is the user-facing word for a tenant — one of the separate client organisations you support. The Companies page is where you create them, and where you tell FreeITSM how to recognise each one's inbound email so it lands in the right place.</p>
        </div>
    </div>
    <p>You don't switch multi-company mode on. FreeITSM works it out by counting companies:</p>
    <div class="help-cards">
        <div class="help-card">
            <h4>One company (the default)</h4>
            <p>A fresh install has a single silent <strong>Default</strong> company. The multi-company extras stay hidden — no email-routing fields, no public-domains list. It just behaves like an ordinary single-organisation install.</p>
        </div>
        <div class="help-card">
            <h4>Two or more (MSP mode)</h4>
            <p>The moment you add a second company, multi-company behaviour wakes up automatically: email domains, specific senders, the routing summary and the public email-domains card all appear.</p>
        </div>
    </div>
    <div class="help-note">Setting up per-company sign-in for requesters is a separate (but closely related) job. See <a href="sso.php">single sign-on for the self-service portal</a> for the step-by-step guide — it routes a person to their own company's identity provider by email, exactly as the email domains here route their messages.</div>
</div>

<!-- 2. Adding companies -->
<div class="help-section" id="adding">
    <div class="help-section-header"><?php echo helpSectionNum('adding'); ?>
        <div>
            <h3>Adding and editing companies</h3>
            <p>Each company is just a name and an active flag to begin with. You add the email routing once it exists.</p>
        </div>
    </div>
    <div class="help-steps">
        <div class="help-step"><div class="help-step-num">1</div><div><strong>Click Add.</strong> Give the company a name your team will recognise (e.g. the client's trading name). New companies are <strong>Active</strong> by default.</div></div>
        <div class="help-step"><div class="help-step-num">2</div><div><strong>Save.</strong> Adding the second company is what flips the install into multi-company mode — the email-routing fields appear from then on.</div></div>
        <div class="help-step"><div class="help-step-num">3</div><div><strong>Re-open the company to configure email.</strong> The email domains, specific senders and the routing summary only show when you <em>edit</em> an existing company on a multi-company install — there's nothing to route with a single company.</div></div>
    </div>
    <h4>Active vs inactive</h4>
    <p>The <strong>Active</strong> toggle controls whether a company is in play. The <strong>Default</strong> company is always active and can't be deactivated — it's the catch-all that keeps the install working.</p>
    <div class="help-note">Editing email routing is only available once a company has been saved, so add the company first, then re-open it to attach its domains and senders.</div>
</div>

<div class="help-section" id="logo">
    <div class="help-section-header"><?php echo helpSectionNum('logo'); ?>
        <div>
            <h3>Company logo</h3>
            <p>Each company can have its own logo. It is shown in the corner of the Files desktop for people working in that company, when <strong>System &rarr; Branding &rarr; Files desktop</strong> is set to show the company logo.</p>
        </div>
    </div>
    <p>Edit a company that has already been saved and use <strong>Choose</strong> under <strong>Logo</strong>. PNG, JPG, GIF or WebP, up to 2 MB. It is saved straight away - there is no need to press Save - and <strong>Remove</strong> takes it off again. A company without a logo shows the organisation logo from Branding.</p>
</div>

<!-- 3. Routing inbound email -->
<div class="help-section" id="email">
    <div class="help-section-header"><?php echo helpSectionNum('email'); ?>
        <div>
            <h3>Routing inbound email by domain</h3>
            <p>When several companies share one inbox, FreeITSM needs to tell whose ticket is whose. An <strong>email domain</strong> is the main key: mail from anyone at that domain is filed under that company.</p>
        </div>
    </div>
    <ul>
        <li>Open a company and add its <strong>email domain(s)</strong> — for example <code>acme.co.uk</code>. A company can have several.</li>
        <li>A message from <code>someone@acme.co.uk</code> arriving on a shared inbox is then attributed to Acme automatically.</li>
        <li>The domains you've added show as chips in the companies list, so you can see the whole routing map at a glance.</li>
    </ul>
    <div class="help-note warn"><strong>Use real, owned domains.</strong> Don't map a public/free-email domain (like <code>gmail.com</code>) to a company — it would scoop up unrelated people. Those are handled by the public email-domains list and by specific senders instead.</div>
</div>

<!-- 4. Personal & free email -->
<div class="help-section" id="senders">
    <div class="help-section-header"><?php echo helpSectionNum('senders'); ?>
        <div>
            <h3>People on personal or free email</h3>
            <p>Not everyone writes in from a company domain. A contractor or a small-business contact might use a personal Gmail or Outlook address that can't safely be mapped by domain. Two tools cover this.</p>
        </div>
    </div>
    <h4>Specific senders (address-level routing)</h4>
    <p>On a company, add a <strong>specific sender</strong> — a single full email address (e.g. <code>jo.bloggs@gmail.com</code>) — to route just that one person to that company, even though their domain is shared. It's the precise complement to domain routing.</p>
    <h4>Public / free-email domains</h4>
    <p>The <strong>Public email domains</strong> card (shown only once you have more than one company) lists the domains FreeITSM treats as personal/free — <code>gmail.com</code>, <code>outlook.com</code> and the like. Mail from these is never auto-attributed by domain, so it can only reach a company via a specific sender. FreeITSM ships with a built-in list (expandable from the card); you can add your own as well. The list is add-only.</p>
    <h4>People you already know</h4>
    <p>When a person is in <strong>People</strong> with a company set, mail from their address files with that company even when nothing else matches - so <code>jo.bloggs@gmail.com</code>, filed under Acme on her People page, reaches Acme without also being added as a specific sender. A company's specific senders and a mapped domain still come first; this only catches mail that would otherwise go to triage. (5.3.0)</p>
    <div class="help-note">Rule of thumb: <strong>domains</strong> route a whole organisation; <strong>specific senders</strong> route one individual; the <strong>public email-domains list</strong> protects shared providers from being mapped by accident.</div>
</div>

<!-- 5. Summary -->
<div class="help-section" id="summary">
    <div class="help-section-header"><?php echo helpSectionNum('summary'); ?>
        <div>
            <h3>How email reaches this company</h3>
            <p>Every company's edit screen has a read-only <strong>How email reaches this company</strong> panel. It's derived from everything above, so you can confirm the routing without guessing — change a domain or sender and the summary updates.</p>
        </div>
    </div>
    <p>It spells out each way mail can land here:</p>
    <div class="help-table"><table>
        <tr><th>Path</th><th>What it means</th></tr>
        <tr><td><strong>Pinned inbox</strong></td><td>A mailbox dedicated to this company — everything that arrives there is theirs, no domain matching needed.</td></tr>
        <tr><td><strong>Shared inbox</strong></td><td>A shared mailbox where this company is recognised by its matched <strong>domains</strong> and/or <strong>specific senders</strong> (the panel lists exactly which).</td></tr>
    </table></div>
    <p>The panel also surfaces warnings worth acting on — for instance a company with domains but no shared inbox to match them on, or an inbox that isn't authenticated. The <strong>Default</strong> company additionally catches anything no other company claims, so nothing is ever dropped.</p>
    <div class="help-note ok"><strong>If the summary shows no route,</strong> the company won't receive any mail yet: add an email domain or a specific sender, or pin it an inbox, and the panel will fill in.</div>
</div>

<!-- GH #279: outside reference, tax ID, search and syncing from an ERP -->
<div class="help-section" id="references">
    <div class="help-section-header"><?php echo helpSectionNum('references'); ?>
        <div>
            <h3>Outside reference, tax ID and syncing from your ERP</h3>
            <p>For when your customers live in another system - an ERP or CRM - and FreeITSM should follow it.</p>
        </div>
    </div>
    <ul>
        <li><strong>Outside reference</strong> - the company's ID in that system. Optional, and no two companies can share one.</li>
        <li><strong>Tax ID</strong> - the company's tax or VAT number, for countries where that is how a business is known. Optional, and unique too.</li>
        <li>Both show under the company's name in the list and on its <strong>People</strong> page.</li>
        <li><strong>Search</strong> above the list finds a company by name, outside reference, tax ID, ticket code or email domain - for when there are hundreds.</li>
    </ul>
    <p><strong>Keeping them in step:</strong> the REST API can create and update companies, and <code>POST /companies/upsert</code> creates or updates by outside reference - so your ERP can send its whole customer list every night without making duplicates. It needs an API key that acts as a System administrator and covers every company (System &rarr; API). The full reference is on <strong>System &rarr; API &rarr; Documentation</strong> under <em>Companies</em>.</p>
</div>

<!-- 6. One company supporting another (GH #228) -->
<div class="help-section" id="support">
    <div class="help-section-header"><?php echo helpSectionNum('support'); ?>
        <div>
            <h3>One company supporting another</h3>
            <p>Sometimes one company gives IT support to another - Support Co looks after Acme's people, say. Each person still belongs to <strong>one</strong> company in FreeITSM. There are two ways to set this up; pick the one that matches how you work.</p>
        </div>
    </div>
    <div class="help-cards">
        <div class="help-card">
            <h4>1. Support Co's analysts work inside Acme</h4>
            <p>Give Support Co's analysts access to the Acme company (<a href="analysts.php">Analysts</a> or <a href="teams.php">Teams</a> &rarr; company access). Acme's tickets stay in Acme, and Support Co's analysts see and work them there. Nothing to set on this page. Best when Support Co simply <em>is</em> Acme's service desk.</p>
        </div>
        <div class="help-card">
            <h4>2. Acme's people send tickets to Support Co</h4>
            <p>Edit <strong>Support Co</strong> and use <strong>Supports other companies</strong>. Best when Acme has its own IT as well, and only some requests go to Support Co - so Acme's own tickets and the ones sent to Support Co stay apart.</p>
        </div>
    </div>
    <h4>The two ticks</h4>
    <p>Set on the company giving the support, one row per company it supports. Each tick saves as soon as you click it. Both are off until you tick them, so nothing changes until you do.</p>
    <div class="help-table"><table>
        <tr><th>Tick</th><th>What it does</th></tr>
        <tr><td><strong>Don't warn</strong></td><td>When somebody from Acme emails Support Co, the ticket is filed under Support Co - correctly - but the reading pane would say <em>"Filed under Support Co, but the requester looks like Acme"</em>. With this ticked, that is expected, so the warning is not shown. Only that way round: an Acme ticket from a Support Co person still warns.</td></tr>
        <tr><td><strong>Portal</strong></td><td>Acme's people get a <strong>Raise with</strong> choice on the portal's New ticket page: Acme (their own, chosen to begin with) or Support Co. Choosing Support Co files the ticket under Support Co, with Support Co's mailboxes, categories, ticket types and questions. Their Knowledge, catalogue and everything else on their portal stay Acme's. Acme managers see those tickets in <strong>Team tickets</strong> too.</td></tr>
    </table></div>
    <div class="help-note"><strong>Dismiss is remembered.</strong> Pressing <strong>Dismiss</strong> on a wrong-company warning hides it on that ticket for good - unless it would later suggest a different company. To stop the warning for every ticket from a company you support, use <strong>Don't warn</strong> instead.</div>
    <div class="help-note warn"><strong>Why not let a person belong to two companies?</strong> Almost everything on the portal follows a person's company - which Knowledge articles they read, the catalogue, the mailboxes, who their manager can see. A person in two companies would need a second answer to every one of those, and different organisations would want different answers. A link between companies keeps all of that exactly as it is, and only changes where a ticket goes.</div>
</div>
<!-- GH #398: one person raising requests for several companies -->
<div class="help-section" id="acts-for">
    <div class="help-section-header"><?php echo helpSectionNum('acts-for'); ?>
        <div>
            <h3>One person raising requests for several companies</h3>
            <p>Sometimes one person raises - and pays for - requests for several companies: an accounts team looking after nine satellite companies, say. Give that person their own company as usual, then list the others under <strong>May also raise requests for</strong> when you edit them (People or Tickets &rarr; Users). Only companies you can work in yourself can be added.</p>
        </div>
    </div>
    <ul>
        <li>On the portal's New ticket page they get <strong>This request is for</strong>: their own company, chosen to begin with, then the others on their list. The ticket is filed under the company chosen - with that company's mailboxes, categories, ticket types and questions - and appears in their <strong>My tickets</strong> with all the rest.</li>
        <li><strong>Each ticket still belongs to one company</strong>, so who can see it, reporting, SLAs and company-scoped analysts work exactly as before. Everything else on their portal (Knowledge, the catalogue) stays their own company's.</li>
        <li>The list is the permission: a company receives portal requests only from its own people and from people who have it on their list. A company that is no longer active is not offered.</li>
        <li>Each change is in the person's history. The REST API reads and replaces the list as <code>acts_for</code> on <code>/users/{id}</code>.</li>
    </ul>
    <div class="help-note">Where a whole company is supported by another, use <a href="#support">One company supporting another</a> instead: every person in it gets the choice, with no list to keep.</div>
</div>

<!-- GH #358: many companies -->
<div class="help-section" id="lists">
    <div class="help-section-header"><?php echo helpSectionNum('lists'); ?>
        <div>
            <h3>Many companies: searching the lists</h3>
            <p>With dozens - or thousands - of companies, a plain list is hard to pick from. Once a company list is longer than the number under <strong>Company lists</strong> on this page (15 unless you change it), it becomes a box you <strong>type in to search</strong>, showing 10 at a time.</p>
        </div>
    </div>
    <ul>
        <li><strong>Every company list</strong> - moving a ticket, task, change or asset, a new ticket or asset, a contract, project, knowledge article, mailbox, person and the rest - becomes a search box past that number. Type part of a name; accents do not matter.</li>
        <li><strong>The company switcher</strong> at the top of every page gets a search box too, and no longer lists every company.</li>
        <li><strong>Right-click Move to company</strong> on tickets, tasks and changes shows a search box and the first 10.</li>
        <li><strong>Lists of company tickboxes</strong> - an analyst's or a team's companies, an API key's companies, ticket type rules and the companies one supports - get a search box that narrows the list; every tick stays as it was.</li>
        <li><strong>0</strong> makes every company list a search box. On an install with one company nothing changes at all.</li>
    </ul>
</div>
<?php require __DIR__ . '/_bottom.php'; ?>
