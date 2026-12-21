<?php
/**
 * System Help - AI activity (includes/ai_activity.php).
 * The help's job: what is recorded and what is not, why prompts are off by default
 * and who may read them, the SIEM file, and how long everything is kept.
 */
require __DIR__ . '/_init.php';

$helpSlug = 'ai-activity';
require __DIR__ . '/_top.php';
?>

<!-- 1. Overview -->
<div class="help-section" id="overview">
    <div class="help-section-header"><?php echo helpSectionNum('overview'); ?>
        <div>
            <h3>What is recorded</h3>
            <p>Every time FreeITSM sends something to an AI provider, one row is added here - whichever feature sent it: ticket summaries, reply clean-up, the Knowledge Assistant, the Projects and CMDB assistants, Talk, Warbot, the help assistant, search by meaning, the RFP Builder and the rest.</p>
        </div>
    </div>
    <p>Each row says <strong>which feature</strong>, <strong>which provider and model</strong>, <strong>who it was for</strong> (an analyst, a portal user, an API key, or a background job), <strong>which record</strong> it was about where the feature says so, <strong>the page</strong> it came from, <strong>how many tokens</strong> it used, <strong>how long</strong> it took and <strong>whether it worked</strong> - with the reason when it did not.</p>
    <div class="help-note"><strong>The text itself is not recorded.</strong> What was sent to the AI and what came back can hold personal details from tickets, so the log keeps only the facts above unless you switch on <em>Keep prompts and responses</em>.</div>
    <p>Failures are recorded too. A call that fails still tells the person using the feature what went wrong; the row here is so you can see the pattern - a key that expired, a model that was retired, a provider that was down.</p>
</div>

<!-- 2. Reading the log -->
<div class="help-section" id="reading">
    <div class="help-section-header"><?php echo helpSectionNum('reading'); ?>
        <div>
            <h3>Reading the log</h3>
            <p>Filter by feature, person, outcome, kind and dates; the totals above the table follow the filters.</p>
        </div>
    </div>
    <ul>
        <li><strong>Tokens in / out</strong> are what the provider charges for. Add them up by feature to see where the cost goes - each feature can use its own key and model, so a costly one can be moved to a cheaper model on its own.</li>
        <li><strong>Embeddings</strong> show how many texts were turned into vectors for search by meaning, rather than tokens.</li>
        <li><strong>Live voice session</strong> is one row per Talk live-voice call; the audio goes from the browser to OpenAI, so there is nothing else to record.</li>
        <li><strong>Background job</strong> means nobody was signed in - a scheduled job, such as a project report drafting itself.</li>
    </ul>
    <p><strong>Export</strong> downloads the filtered rows as a spreadsheet (CSV), for an auditor or a cost review.</p>
</div>

<!-- 3. Prompts -->
<div class="help-section" id="prompts">
    <div class="help-section-header"><?php echo helpSectionNum('prompts'); ?>
        <div>
            <h3>Keeping prompts and responses</h3>
            <p>Off by default. Switch it on when you need to look back at exactly what an AI was asked and what it said.</p>
        </div>
    </div>
    <p>Choose how many days to keep them - 7, 30, 90 or 365. After that they are removed by the daily tidy-up, and switching the setting back <strong>off removes everything kept</strong> at the next tidy-up.</p>
    <p><strong>Who may read them</strong> is a list you tick. Being an administrator is not enough: an administrator can see the log, but only the people ticked can open the text, and every time someone opens one it is written to the system log with their name.</p>
    <div class="help-note"><strong>Think about personal data first.</strong> A ticket summary sends the ticket's text; a reply clean-up sends the analyst's draft and the customer's message. Keep the text only as long as you need it, and name as few readers as you can. Confidential tickets are never sent to AI at all unless Tickets -> Settings allows it, so they never appear here.</div>
</div>

<!-- 4. SIEM -->
<div class="help-section" id="siem">
    <div class="help-section-header"><?php echo helpSectionNum('siem'); ?>
        <div>
            <h3>Sending it to a SIEM</h3>
            <p>Tick <em>Also write each call to a log file</em> and FreeITSM writes one JSON line per call to a new file each day, in the folder shown on the page.</p>
        </div>
    </div>
    <p>Point your SIEM's collection agent at that folder - Microsoft Sentinel through the Azure Monitor agent, Splunk's universal forwarder, Wazuh, or anything that follows a file. Each line has the same details as the table: time, feature, provider, model, outcome, tokens, who and where. <strong>Never the prompt or the answer</strong>, whatever the setting above says.</p>
    <p>The folder is the install's protected <code>logs/</code> folder (or the one set by <code>FREEITSM_LOG_DIR</code> on the server), which the web server never serves. Files are removed when they are older than the log itself.</p>
</div>

<!-- 5. Keep -->
<div class="help-section" id="keep">
    <div class="help-section-header"><?php echo helpSectionNum('keep'); ?>
        <div>
            <h3>How long it is kept</h3>
            <p><em>Keep the log for</em> - 30 days to 5 years, or for ever. 365 days to start with.</p>
        </div>
    </div>
    <p>The <strong>AI activity log tidy-up</strong> runs once a day on its own (Reporting -> Logs -> Background jobs shows it). It removes rows older than the days kept, stored text older than its own days, and old log files.</p>
    <p>Every change to these settings is written to the system log with who made it.</p>
</div>

<?php require __DIR__ . '/_bottom.php'; ?>
