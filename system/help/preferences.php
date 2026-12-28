<?php
/**
 * System Help — Preferences.
 */
require __DIR__ . '/_init.php';
$helpSlug = 'preferences';
require __DIR__ . '/_top.php';
?>
<!-- 1. Overview -->
<div class="help-section" id="overview">
    <div class="help-section-header"><?php echo helpSectionNum('overview'); ?>
        <div>
            <h3>What Preferences are</h3>
            <p>Preferences are <strong>personal to you</strong>, not system-wide. Changing one here only affects your own view — it never changes anything for other analysts.</p>
        </div>
    </div>
    <p>There are no Save or Apply buttons. Every control saves the moment you click it, and a brief confirmation or preview tells you it stuck.</p>
    <div class="help-note"><strong>Your settings travel with you.</strong> Choices are stored against your account, so they apply on any computer or browser you sign in from — not just the one you set them on.</div>
</div>

<!-- 2. Language -->
<div class="help-section" id="language">
    <div class="help-section-header"><?php echo helpSectionNum('language'); ?>
        <div>
            <h3>Interface language</h3>
            <p>Pick the language the interface is shown in. The dropdown lists every language FreeITSM ships translations for, with its language code alongside.</p>
        </div>
    </div>
    <p>When you choose a new language the page <strong>reloads</strong> so everything re-renders in your selection. Ticket content and other data you've entered are not translated — only the interface labels, menus and messages.</p>
</div>

<!-- Coming back to a module (GH #376) -->
<div class="help-section" id="module-sections">
    <div class="help-section-header"><?php echo helpSectionNum('module-sections'); ?>
        <div>
            <h3>Coming back to a module</h3>
            <p>Switch on <strong>Reopen the last section of each module</strong> and FreeITSM remembers which section of each module you last used - Assets &rarr; Servers, say.</p>
        </div>
    </div>
    <p>Opening that module again from the menu, the sidebar, the home page or Ctrl+K then takes you back to that section instead of the module's front page. A link to a particular page or record, a bookmark, a notification and the browser's Back button still go exactly where they say, and so do the module's own buttons. Help pages are never remembered. It is off unless you switch it on, and it is remembered in this browser, so another computer starts afresh.</p>
</div>

<!-- Record previews on hover (discussion #459) -->
<div class="help-section" id="record-previews">
    <div class="help-section-header"><?php echo helpSectionNum('record-previews'); ?>
        <div>
            <h3>Record previews</h3>
            <p>The <strong>&#9432;</strong> badge beside a linked record, or beside a result in Global Search, opens a small preview of that record when you click it. Switch on <strong>Open record previews when I hover over the badge</strong> to have it open when you rest the mouse on the badge as well.</p>
        </div>
    </div>
    <p>With it on, the preview opens after a short pause, so moving the mouse down a list does not open one for every badge it passes. Move the mouse into the preview to reach its <strong>Open</strong> link; move away from both and it closes. Clicking the badge keeps the preview open until you click somewhere else or press <kbd>Escape</kbd>, exactly as it does with the setting off.</p>
    <p>It only applies to a mouse. On a touch screen, and from the keyboard (<kbd>Enter</kbd> or <kbd>Space</kbd> on the badge), previews open and close exactly as before. It is off unless you switch it on.</p>
</div>

<!-- Module order (GH #187) -->
<div class="help-section" id="module-order">
    <div class="help-section-header"><?php echo helpSectionNum('module-order'); ?>
        <div>
            <h3>Module order</h3>
            <p>Put the modules you use most first - on the <strong>Display</strong> tab.</p>
        </div>
    </div>
    <p>The order you choose is used in three places: the <strong>waffle menu</strong>, the <strong>home page</strong>, and the <strong>Ctrl+K</strong> "Go to" list - so Ctrl+K then Enter takes you to whichever module you put first. Move a module by dragging its handle (on a phone, press and hold the handle), with its arrow buttons, or by selecting it and pressing <kbd>Alt</kbd> with the up or down arrow.</p>
    <ul>
        <li>It is yours alone, and follows you to any browser or device you sign in from.</li>
        <li>It changes the order only. Which modules you can open is decided by your administrator, exactly as before.</li>
        <li>A module you cannot open today keeps its place, so if you are given it later it appears where it always would have.</li>
        <li>A module added in a later update joins the list on its own, in its usual place.</li>
        <li><strong>Reset</strong> puts the standard order back.</li>
    </ul>
</div>

<!-- Settings pages: Tabs or One page (GH #399) -->
<div class="help-section" id="settings-view">
    <div class="help-section-header"><?php echo helpSectionNum('settings-view'); ?>
        <div>
            <h3>Settings pages: Tabs or One page</h3>
            <p>Every module's <strong>Settings</strong> page has a <strong>Tabs</strong> / <strong>One page</strong> switch beside its tab bar. The choice is yours, and is not made here: you make it on any settings page and it applies to all of them.</p>
        </div>
    </div>
    <ul>
        <li><strong>Tabs</strong> is the page as it has always been: one tab at a time.</li>
        <li><strong>One page</strong> shows every section at once, one under another, with an index down the left that follows you as you scroll - click a name to jump to it - and a <strong>Search settings</strong> box that hides the sections that do not mention what you type. A tab that is really a separate page is listed in the index with an arrow and opens that page.</li>
        <li>Your choice is saved to your account, so it follows you to any browser. A link to a particular settings tab still opens at that section.</li>
        <li>On a phone the page always shows tabs, and a settings page with only one section has nothing to switch.</li>
    </ul>
</div>

<!-- Money (GH #189) -->
<div class="help-section" id="money">
    <div class="help-section-header"><?php echo helpSectionNum('money'); ?>
        <div>
            <h3>Money</h3>
            <p>How amounts of money are written for you - <code>£1,234.56</code>, <code>1.234,56 €</code> or <code>Rp 1.500.000</code>.</p>
        </div>
    </div>
    <p>Left on <strong>Use the system default</strong>, you see whatever your administrator chose in <strong>System - Currencies</strong>. Choose <strong>Choose my own</strong> to pick the separators, where the symbol goes, and the decimal places for every currency. Under <strong>Particular currencies</strong> you can give one currency a format of its own - euros the German way, say, while everything else stays as it is.</p>
    <p>It changes only how amounts <em>look</em> on your screen. The currency of a contract, licence or project, and the amount itself, stay exactly as they are, and nobody else sees your choice. It is saved as soon as you change it.</p>
</div>

<!-- 3. Toasts -->
<div class="help-section" id="toasts">
    <div class="help-section-header"><?php echo helpSectionNum('toasts'); ?>
        <div>
            <h3>Notifications (toasts)</h3>
            <p>Toasts are the small pop-up messages that confirm an action or report an error. Two settings control where they appear and how they move.</p>
        </div>
    </div>
    <div class="help-cards">
        <div class="help-card">
            <h4>Position</h4>
            <p>A 3&times;3 grid representing your screen. Click any of the nine cells — top/middle/bottom by left/centre/right — to choose the corner or edge toasts appear in. A sample toast previews your choice.</p>
        </div>
        <div class="help-card">
            <h4>Animation</h4>
            <p>Choose <strong>Slide</strong> (toasts glide in from the edge) or <strong>Fade</strong> (they fade in on the spot). A sample previews each.</p>
        </div>
    </div>
    <div class="help-note">If you set these before they became account settings, your old per-browser choices are migrated to your account automatically the first time you open this page.</div>
</div>

<!-- The notification bell (Notifications tab) -->
<div class="help-section" id="bell">
    <div class="help-section-header"><?php echo helpSectionNum('bell'); ?>
        <div>
            <h3>The notification bell</h3>
            <p>The <strong>Notifications</strong> tab decides what reaches the bell in the header, and how you hear about it. Toasts, above, are a different thing: they confirm what you just did.</p>
        </div>
    </div>
    <div class="help-cards">
        <div class="help-card">
            <h4>What reaches the bell</h4>
            <p>One switch per kind of event - a ticket assigned to you, a reply, a task you were put on, a comment, and so on. Turning one off only changes your own bell. You are never told about something you did yourself.</p>
        </div>
        <div class="help-card">
            <h4>Chime</h4>
            <p>A short sound when something new arrives. <strong>No sound</strong> until you pick one; <strong>Play</strong> previews it.</p>
        </div>
        <div class="help-card">
            <h4>Desktop notifications</h4>
            <p>Each new item in the bell also appears as a notification on your computer - in Edge on Windows, a normal Windows notification - so you see it while working in another window. Clicking it opens the ticket or task.</p>
            <p>Your browser asks whether to allow notifications from this site when you turn it on. If you say no, the switch goes back off and the page says how to allow them later. <strong>Test</strong> shows a sample.</p>
        </div>
        <?php /* GH #365: the bell's (i) panel. */ ?>
        <div class="help-card">
            <h4>Why is this here?</h4>
            <p>Every row in the bell has an <strong>(i)</strong> beside its <strong>x</strong>. It opens the row to say who did it (a person, or a workflow, email or FreeITSM itself, marked <em>automatic</em>), how (on screen, through the API, by a workflow, when mail arrived), when, and why it reached you - you own the ticket, you are in the team it was handed to, you are watching it.</p>
            <p>It also shows the matching line from the ticket's Audit, with a tick when the history agrees and a warning naming who the history says made the change when it does not. It only explains your own notifications, and says so if you can no longer see the ticket.</p>
        </div>
        <div class="help-card">
            <h4>Clearing them, and long lists</h4>
            <p>The <strong>x</strong> on a row clears it, after you confirm. The bell stays open while you do, so you can work down a list one row at a time; it closes by itself when you clear the last one. With the keyboard, focus moves on to the next row's <strong>x</strong>.</p>
            <p>When the list is longer than the panel, a round button at the bottom jumps to the end, and from the end back to the top. The self-service portal's bell works the same way. <em>(5.15.0, contributed by @cloudcogsio.)</em></p>
        </div>
        <div class="help-card">
            <h4>Tasks assigned to you</h4>
            <p><strong>Email me when a task is assigned to me</strong> sends an email whenever a task is created for you or handed to you from someone else, written in your own interface language. Nothing is sent for a task you assign to yourself. Off unless you turn it on.</p>
        </div>
    </div>
    <div class="help-note"><strong>Desktop notifications need FreeITSM open in a tab.</strong> Minimised or behind other windows is fine; with the browser closed nothing arrives. Browsers also only allow them on a site opened over <strong>https</strong>. The task email needs a mailbox able to send - the same one password resets use - and each one appears in the send log as <em>Task assigned</em>.</div>
</div>

<!-- 4. Left panels -->
<div class="help-section" id="panels">
    <div class="help-section-header"><?php echo helpSectionNum('panels'); ?>
        <div>
            <h3>Left-panel visibility</h3>
            <p>Several modules have a left-hand panel for navigation. This list gives you one toggle per module so you can decide, per module, whether that panel is always on screen or tucked away until you need it.</p>
        </div>
    </div>
    <p>Each toggle offers two modes:</p>
    <ul>
        <li><strong>Always</strong> — the panel stays pinned open whenever you're in that module.</li>
        <li><strong>Hover</strong> — the panel collapses to reclaim space and slides out when you move the pointer to the edge.</li>
    </ul>
    <p>The modules with their own panel toggle here are Knowledge, Process Mapper, Contracts, Calendar, Tasks, CMDB, Change Management, Asset Management and System Wiki.</p>
    <div class="help-note">Where a module also has its own settings page, the same toggle lives there too — both edit the one setting, so changing it in either place has the same effect.</div>
</div>

<!-- 5. Display options -->
<div class="help-section" id="display">
    <div class="help-section-header"><?php echo helpSectionNum('display'); ?>
        <div>
            <h3>Display options</h3>
            <p>Small choices about how the screen behaves for you.</p>
        </div>
    </div>
    <div class="help-cards">
        <div class="help-card">
            <h4>Mission Control chart fill</h4>
            <p>Sets how charts on the Mission Control dashboard are filled: <strong>Plain</strong> (solid colour) or <strong>Gradient</strong> (a graded fill). Purely cosmetic — it changes the look, not the data.</p>
        </div>
        <div class="help-card">
            <h4>Closing the search panel</h4>
            <p>The search panel in Tickets, Change Management, Problem Management and Contracts can be dragged out of the way and left open, so by default only its <strong>✕</strong> or the <strong>Escape</strong> key closes it. That suits searching once and then clicking down the results looking for the right ticket.</p>
            <p>Turn on <strong>Close it when I click away</strong> if you would rather it got out of the way on its own. It then closes as soon as you click the folder list, the ticket list or the toolbar. Clicking the ticket you just found — or its properties — leaves it open, so changing something on the ticket the search gave you does not throw the search away.</p>
            <p><strong>Escape always closes it</strong>, whichever way this is set.</p>
        </div>
        <div class="help-card">
            <h4>Live updates</h4>
            <p>How often an open page checks for changes other people make - the ticket list and folder counts, the ticket you have open, the tasks board, an open task and the bell - and catches up on its own: every <strong>15 seconds</strong> (the default), <strong>30 seconds</strong>, <strong>every minute</strong>, or <strong>Off</strong>. It pauses while the tab is in the background and catches up as soon as you come back, and a reply or note you are writing is never thrown away. A new choice applies from the next page you open.</p>
            <p>With it <strong>Off</strong> you refresh by hand, although the ticket list still checks for new email and chat messages once a minute.</p>
        </div>
        <?php /* Discussion #487 */ ?>
        <div class="help-card">
            <h4>Open Tickets on</h4>
            <p>Under <strong>Ticket list</strong>: the folder Tickets opens on - <strong>All tickets</strong> (the default), <strong>My tickets</strong> (the tickets assigned to you, however the folders are grouped) or <strong>Unassigned</strong>. A link that opens a particular ticket or status still goes straight there. To see only your own tickets in every folder, use <strong>Mine</strong> in the view filter above the ticket list - it is remembered too.</p>
        </div>
        <div class="help-card">
            <h4>My company for new tickets</h4>
            <p>Shown only when you can reach more than one company. In the all-companies view, <strong>New ticket</strong> asks which company a ticket is for; choose one here to have it chosen for you. You can still change it on the form, and if you can no longer reach that company, nothing is chosen.</p>
        </div>
        <?php /* GH #409 */ ?>
        <div class="help-card">
            <h4>Company at sign-in</h4>
            <p>Also shown only when you can reach more than one company. Switch on <strong>Start in the company I last used</strong> and each sign-in opens in the company you last picked in the company switcher - or in All companies - instead of the Default company. A company you can no longer see, or one that has been deactivated, is skipped. Off unless you switch it on.</p>
            <p>New tickets are filed to the company you are working in, so glance at the switcher before you create one.</p>
        </div>
        <?php /* Discussion #388 */ ?>
        <div class="help-card">
            <h4>Watchtower refreshes every</h4>
            <p>How often the Watchtower dashboard fetches fresh numbers: every <strong>1, 2, 5, 10 or 15 minutes</strong>, 5 unless you choose. A short time suits a screen on the wall - a user signed in just for it stays signed in, because every refresh keeps the session alive.</p>
        </div>
        <div class="help-card">
            <h4>Change list labels</h4>
            <p>How Risk, Priority, Type and Status show in the Change Management list: <strong>Coloured</strong>, as coloured text with a dot (the default), or <strong>Plain text</strong>. The change itself, the table and the PDF are not affected.</p>
        </div>
    </div>
</div>

<!-- Tasks -->
<div class="help-section" id="tasks">
    <div class="help-section-header"><?php echo helpSectionNum('tasks'); ?>
        <div>
            <h3>Tasks</h3>
            <p>Four choices about how the Tasks module works for you.</p>
        </div>
    </div>
    <div class="help-cards">
        <div class="help-card">
            <h4>Opening a task</h4>
            <p>On the board: in the <strong>side panel</strong>, which keeps the board visible, or in a <strong>large window</strong> with room for the description and comments. The expand button on a task changes the same setting.</p>
            <p>On the Table, Calendar and Timeline: a <strong>quick look</strong> (status, dates, assignee and the description, with an Edit button), or <strong>the full task</strong> - the board's editor, with subtasks, checklists and comments - in the same panel.</p>
        </div>
        <div class="help-card">
            <h4>Subtasks on the task calendar</h4>
            <p>Parent tasks only, tasks and subtasks together, or subtasks alone. The calendar's own <strong>Show</strong> control changes the same setting.</p>
        </div>
        <div class="help-card">
            <h4>Subtasks on the task board</h4>
            <p>A task's subtasks are listed under its card on the board. Choose <strong>All subtasks</strong>, <strong>Only the ones still to do</strong>, or <strong>None - just the count</strong>; the card always shows its count, and clicking the count shows or hides that one card's list. The same choice is in the Tasks sidebar.</p>
        </div>
        <div class="help-card">
            <h4>Empty work sections on a task</h4>
            <p>A task's Work view has Checklists, Forms, Procedures and Follow-ups. <strong>Show them in full</strong> keeps an empty one open with its attach and create controls; <strong>Fold empty ones to a heading</strong> shows it as, say, <em>Checklists (0)</em>, which opens with a click.</p>
        </div>
    </div>
</div>

<!-- My work calendar -->
<div class="help-section" id="workcal">
    <div class="help-section-header"><?php echo helpSectionNum('workcal'); ?>
        <div>
            <h3>My work calendar</h3>
            <p>Your scheduled tickets and tasks, in the calendar you actually use.</p>
        </div>
    </div>
    <div class="help-cards">
        <div class="help-card">
            <h4>Off, Add to my calendar, or Subscribe link</h4>
            <p><strong>Add to my calendar</strong> writes real appointments into your calendar and needs a connection set up by an administrator under <a href="calendar-sync.php">Calendar sync</a>. <strong>Subscribe link</strong> gives you a private link any calendar app can read, with nothing to set up.</p>
        </div>
        <div class="help-card">
            <h4>Which calendar</h4>
            <p>If your system has more than one calendar connection - Microsoft 365 and a CalDAV server, say - pick yours here. With only one there is nothing to choose. Moving to another takes your appointments out of the old calendar first.</p>
        </div>
        <div class="help-card">
            <h4>A CalDAV server</h4>
            <p>You sign in with your own calendar account, press <strong>Find</strong> and choose a calendar. An app password is the better choice where your server offers them. <strong>Forget</strong> takes the appointments back out and forgets the sign-in.</p>
        </div>
    </div>
    <p>The full guide, with each route compared, is <a href="../../tickets/help-calendar-sync.php">Tickets → Calendar sync</a>.</p>
</div>

<!-- Links (discussion #599) -->
<div class="help-section" id="links">
    <div class="help-section-header"><?php echo helpSectionNum('links'); ?>
        <div>
            <h3>Links</h3>
            <p>The <strong>Links</strong> tab is here when your administrator lets people keep links of their own, or has made you an editor of a link group.</p>
        </div>
    </div>
    <ul>
        <li><strong>My links</strong> - your own links, first on the app launcher's Links tab and in Ctrl+K. Only you see them.</li>
        <li><strong>Groups you look after</strong> - the shared link groups you are an editor of: add, change, order and remove their links. Who sees a link by role, location or department stays with administrators.</li>
    </ul>
    <p>More in <a href="links.php">Links</a>.</p>
</div>

<?php require __DIR__ . '/_bottom.php'; ?>
