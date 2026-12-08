<?php
/**
 * System Help - Talk (voice assistant stage 2; wiki Voice-Assistant-Design, Talk).
 * The point to land first: what leaves the server, then that it can only read.
 */
require __DIR__ . '/_init.php';

$helpSlug = 'talk';
require __DIR__ . '/_top.php';
?>

<!-- 1. Overview -->
<div class="help-section" id="overview">
    <div class="help-section-header"><?php echo helpSectionNum('overview'); ?>
        <div>
            <h3>What Talk is</h3>
            <p>One page where you ask FreeITSM about anything you look after - by voice or by typing - and get a short spoken-style answer.</p>
        </div>
    </div>
    <p><em>"What is in my queue?"</em>, <em>"Is anything about to breach?"</em>, <em>"Tell me about ticket 1234"</em>, <em>"What is waiting for my approval?"</em>, <em>"Which projects are off track?"</em>, <em>"Who is on call?"</em>, <em>"What is due this week?"</em>, <em>"How many Visio licences are left?"</em> Talk looks the answer up with the same tools the MCP server offers, <strong>as the person asking</strong>: only what they can open, in their companies and departments.</p>
    <div class="help-cards cols-3">
        <div class="help-card"><strong>Read-only</strong><span>It cannot change, assign, approve or close anything - it tells you where to do that.</span></div>
        <div class="help-card"><strong>Hands-free</strong><span>Tick <em>Read answers aloud</em> and <em>Hands-free</em>, and it listens again after each answer - for the car.</span></div>
        <div class="help-card"><strong>No transcript kept</strong><span>The conversation lives in the page. FreeITSM keeps only a daily count and which tickets' text was read.</span></div>
    </div>
</div>

<!-- 1a. What you can ask -->
<div class="help-section" id="ask">
    <div class="help-section-header"><?php echo helpSectionNum('ask'); ?>
        <div>
            <h3>What you can ask</h3>
            <p>Each line is one tool. Talk and an AI assistant connected through MCP use the same tools, so everything here works in both. You only get answers about what you could open on screen yourself.</p>
        </div>
    </div>
    <div class="help-table"><table>
        <thead><tr><th>Module</th><th>For example</th></tr></thead>
        <tbody>
            <tr><td>Tickets</td><td><em>"What is in my queue?"</em>, <em>"Is anything about to breach?"</em>, <em>"Tell me about ticket 1234"</em>, <em>"Are there any open incidents?"</em></td></tr>
            <tr><td>Changes</td><td><em>"Tell me about CHG-0042"</em>, <em>"What is the rollback plan for change 42?"</em>, <em>"What changes are happening this week?"</em>, <em>"What is waiting for my approval?"</em></td></tr>
            <tr><td>Problems</td><td><em>"Is there a workaround for the printer problem?"</em>, <em>"Tell me about PRB-00012"</em>, <em>"Any known errors about VPN?"</em></td></tr>
            <tr><td>Tasks and checklists</td><td><em>"What is due this week?"</em>, <em>"Tell me about task 88"</em>, <em>"How far through the starter checklist is ticket 1234?"</em></td></tr>
            <tr><td>Assets</td><td><em>"Who has LT0001?"</em>, <em>"Is LAPTOP-042 still under warranty?"</em>, <em>"Which leased laptops are due back this quarter?"</em></td></tr>
            <tr><td>CMDB</td><td><em>"What is EXCH01 connected to?"</em>, <em>"What runs on the SAN?"</em></td></tr>
            <tr><td>Contracts</td><td><em>"Which contracts need notice this month?"</em>, <em>"Who do we ring at the printer supplier?"</em></td></tr>
            <tr><td>Knowledge</td><td><em>"Do we have an article about the VPN?"</em>, <em>"Which of my articles need reviewing?"</em></td></tr>
            <tr><td>Calendar</td><td><em>"What is on today?"</em>, <em>"Anything in the calendar this week?"</em></td></tr>
            <tr><td>Morning checks</td><td><em>"How did this morning's checks go?"</em>, <em>"Which checks keep going amber?"</em></td></tr>
            <tr><td>Service status</td><td><em>"Is email down?"</em>, <em>"How reliable was email this month?"</em></td></tr>
            <tr><td>Watchtower</td><td><em>"Is anything on fire?"</em>, <em>"What needs my attention this morning?"</em> - not for an AI app whose key is limited to some companies.</td></tr>
            <tr><td>Domains</td><td><em>"Which domains expire this month?"</em>, <em>"Are any certificates about to run out?"</em></td></tr>
            <tr><td>Workflows</td><td><em>"Did any workflows fail overnight?"</em>, <em>"Why is the new-starter workflow failing?"</em></td></tr>
            <tr><td>Training (LMS)</td><td><em>"What training do I have to do?"</em> - and, for LMS managers, <em>"Is anyone in my team behind on training?"</em></td></tr>
            <tr><td>Reporting</td><td><em>"What report packs do we have?"</em>, <em>"Is there a pack about SLAs?"</em> (names only - open a pack to see its figures)</td></tr>
            <tr><td>Files and diagrams</td><td><em>"Where is the network diagram PDF?"</em>, <em>"Which diagrams show the core switch?"</em>, <em>"Is there a process map for onboarding?"</em> - names only, only what you can open; not for a key limited to some companies.</td></tr>
            <tr><td>Engineering wiki</td><td><em>"Which table holds leases?"</em> - administrators only.</td></tr>
            <tr><td>Software, forms, projects</td><td><em>"How many Visio licences are left?"</em>, <em>"What requests are waiting for me?"</em>, <em>"Which projects are off track?"</em></td></tr>
            <tr><td>People, starters and leavers</td><td><em>"Who is Jane Smith?"</em>, <em>"Who starts on Monday?"</em> - only once allowed on <a href="ai-tools.php">System -&gt; AI tools</a>, because they carry personal details.</td></tr>
        </tbody>
    </table></div>
    <p>Answers only cover the companies and departments you can see. Anything outside them is left out, and where it matters Talk says how many it left out ("and 2 linked tickets you cannot see"). The full list of tools, with what each returns, is on the wiki's <strong>MCP Server</strong> page.</p>
</div>

<!-- 2. What leaves -->
<div class="help-section" id="leaves">
    <div class="help-section-header"><?php echo helpSectionNum('leaves'); ?>
        <div>
            <h3>What leaves the server</h3>
            <p>Read this before switching it on.</p>
        </div>
    </div>
    <ul>
        <li><strong>To your AI provider:</strong> each question, and what FreeITSM finds to answer it - ticket subjects and owners, and the text of a ticket someone asks about. Confidential tickets are never sent (unless Tickets -&gt; Settings allows it).</li>
        <li><strong>Which answers may go at all</strong> is yours to choose on <a href="ai-tools.php">System -&gt; AI tools</a>: untick a tool and Talk cannot use it. Tools that carry personal details (who someone is, starters and leavers) start unticked.</li>
        <li><strong>To Google or Microsoft (Speak button only):</strong> Chrome and Edge turn speech into text on their servers. Switch <em>Offer the Speak button</em> off for typing only. Answers are read aloud by the browser itself.</li>
    </ul>
</div>

<!-- 3. Turning it on -->
<div class="help-section" id="turning-on">
    <div class="help-section-header"><?php echo helpSectionNum('turning-on'); ?>
        <div>
            <h3>Turning it on</h3>
            <p>System -&gt; Talk.</p>
        </div>
    </div>
    <ol>
        <li>Set up <strong>The AI it uses</strong> - its own provider, model and key, so no module's AI changes and its cost shows on its own. It looks things up with several tools for one question, so pick a capable model.</li>
        <li>Tick <strong>Turn Talk on</strong>, and tick <strong>who has it</strong> - nobody has it until you do. They get a microphone button in the header.</li>
        <li>Choose whether to <strong>offer the Speak button</strong>, and the <strong>questions per person per day</strong> (default 100 - every question is paid for by your key).</li>
    </ol>
</div>

<!-- 3b. Live voice -->
<div class="help-section" id="live">
    <div class="help-section-header"><?php echo helpSectionNum('live'); ?>
        <div>
            <h3>OpenAI live voice</h3>
            <p>A natural conversation, like a phone call - answers start in under a second and you can interrupt.</p>
        </div>
    </div>
    <p>Under <strong>How Talk speaks</strong>, choose <strong>OpenAI live voice</strong>. The AI under <em>The AI it uses</em> must be OpenAI, with a key. Then pick the <strong>live model</strong>:</p>
    <ul>
        <li><strong>gpt-realtime</strong> - one model listens, talks and looks things up itself. Choose its <strong>voice</strong> (OpenAI recommends marin or cedar).</li>
        <li><strong>gpt-live</strong> - a voice that talks, handing the thinking to the model under <em>The AI it uses</em> (an OpenAI model, such as gpt-6-luna), which looks things up.</li>
    </ul>
    <p>On the Talk page the big button becomes a <strong>phone</strong>: press it, allow the microphone, and just talk; press it again to hang up. Live voice is paid per minute: <strong>Live minutes per person per day</strong> (default 30) hangs up the call when they run out - typing still works. While a call is open the sound goes to OpenAI; your key never reaches the browser - FreeITSM makes the call to OpenAI and runs every lookup itself, as the person talking.</p>
</div>

<!-- 4. Defences -->
<div class="help-section" id="defences">
    <div class="help-section-header"><?php echo helpSectionNum('defences'); ?>
        <div>
            <h3>Text written by outsiders</h3>
            <p>A customer's email could try to give the AI instructions. FreeITSM makes that harder - it cannot make it impossible.</p>
        </div>
    </div>
    <p>Whenever Talk (or an MCP key) reads a ticket's text for an AI: links and email addresses are taken out; sentences that read like instructions to an AI are replaced with <em>[possible instruction removed]</em>; the text is marked as written by outsiders, never to be obeyed; only so many tickets can be read in an hour (System -&gt; API -&gt; Threat protection, default 30); and every ticket read is recorded - listed at the bottom of System -&gt; Talk. Because Talk can only read, the worst a planted sentence can do is mislead an answer - check anything surprising in the ticket itself.</p>
</div>

<?php require __DIR__ . '/_bottom.php'; ?>
