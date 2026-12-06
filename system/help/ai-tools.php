<?php
/**
 * System Help - AI tools (MCP expansion Wave 1).
 * Which tools Talk and Warbot may use. The help's job: what a tool is, that this
 * decides what reaches the AI provider (not what a person may see), and why
 * sensitive tools start off.
 */
require __DIR__ . '/_init.php';

$helpSlug = 'ai-tools';
require __DIR__ . '/_top.php';
?>

<!-- 1. Overview -->
<div class="help-section" id="overview">
    <div class="help-section-header"><?php echo helpSectionNum('overview'); ?>
        <div>
            <h3>What a tool is</h3>
            <p>A tool is one ready-made question FreeITSM knows how to answer for an AI - "what is due today?", "who uses Visio?", "where has request 812 got to?".</p>
        </div>
    </div>
    <p>When someone asks <strong>Talk</strong> a question, or mentions <strong>Warbot</strong> in a War Room channel, the AI picks the tools that answer it. FreeITSM runs each one as the person asking, so a tool only ever answers with what that person could open on screen, and nothing can be changed - every tool only reads.</p>
    <p>The answer then goes to the AI provider set up for Talk or Warbot (OpenAI, Anthropic, your own model server...), which writes the reply. <strong>This page decides which tools they may use</strong>, so you choose what reaches that provider.</p>
    <div class="help-note"><strong>This is not about who may see what.</strong> Module access, companies and departments already decide that, for every tool. This page is about what leaves your install for the AI provider.</div>
</div>

<!-- 2. Choosing -->
<div class="help-section" id="choosing">
    <div class="help-section-header"><?php echo helpSectionNum('choosing'); ?>
        <div>
            <h3>Choosing the tools</h3>
            <p>Every tool, grouped by module, with a tick for Talk and one for Warbot.</p>
        </div>
    </div>
    <ol>
        <li>Go to <strong>System -> AI tools</strong>.</li>
        <li>Untick a tool you do not want answered through the AI provider, or tick one you do.</li>
        <li>Click <strong>Save</strong>. The change applies to the next question - nobody needs to sign out.</li>
    </ol>
    <p><strong>Defaults</strong> puts every tick back to how it starts; nothing is saved until you click Save.</p>
    <div class="help-note"><strong>New tools appear by themselves.</strong> When a release adds a tool, it is listed here straight away - ticked, unless it is sensitive. You never have to come here to switch a new feature on, and a sensitive one never reaches the provider until you do.</div>
    <p>Each change is written to the system log, with who made it.</p>
</div>

<!-- 3. Sensitive -->
<div class="help-section" id="sensitive">
    <div class="help-section-header"><?php echo helpSectionNum('sensitive'); ?>
        <div>
            <h3>Sensitive tools</h3>
            <p>Marked <span class="help-pill warn">Sensitive</span>, and unticked until you tick them.</p>
        </div>
    </div>
    <p>A sensitive tool's answer carries personal details or ticket text - a person's phone number and manager, who is joining or leaving, what a customer wrote. Whether that may go to your AI provider is a decision for your organisation (your data protection policy, your agreement with the provider), so FreeITSM does not make it for you.</p>
    <div class="help-note warn"><strong>Before ticking one</strong>, check your agreement with the AI provider covers personal data, and whether it keeps or trains on what it is sent.</div>
</div>

<!-- 4. Warbot -->
<div class="help-section" id="warbot">
    <div class="help-section-header"><?php echo helpSectionNum('warbot'); ?>
        <div>
            <h3>Warbot and channels</h3>
            <p>Some rows say <span class="help-pill">Not for a channel</span> under Warbot.</p>
        </div>
    </div>
    <p>Warbot answers in a channel, where everyone in it reads the reply. So it only has tools whose answers are safe for a whole room - counts, states, what is on fire. A tool about one person's own work ("my tasks", "my approvals") or one person's details is never offered to Warbot, whatever is ticked.</p>
    <p>A few tools are the other way round - <span class="help-pill">Warbot only</span> - such as searching the channel's own messages.</p>
</div>

<!-- 5. MCP -->
<div class="help-section" id="mcp">
    <div class="help-section-header"><?php echo helpSectionNum('mcp'); ?>
        <div>
            <h3>Why MCP is not here</h3>
            <p>Outside AI apps (Claude Desktop, ChatGPT...) use the same tools through the MCP server, but they are set up on each API key.</p>
        </div>
    </div>
    <p>An outside AI app brings its own AI, and different keys go to different apps - so what each one may use is ticked on its key under <strong>System -> API</strong>, including <em>Read people's details</em> and the two ticket-text ticks. Nothing on this page changes what an API key can do.</p>
</div>

<?php require __DIR__ . '/_bottom.php'; ?>
