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
