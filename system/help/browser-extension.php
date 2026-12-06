<?php
/**
 * System Help - Browser extension (includes/extension_keys.php).
 * Who may connect, how a person connects, and the move away from the old shared keys.
 */
require __DIR__ . '/_init.php';

$helpSlug = 'browser-extension';
require __DIR__ . '/_top.php';
?>

<!-- 1. Overview -->
<div class="help-section" id="overview">
    <div class="help-section-header"><?php echo helpSectionNum('overview'); ?>
        <div>
            <h3>What it is</h3>
            <p>The FreeITSM Watchtower extension for Chrome and Edge shows your Watchtower summary in the browser toolbar, with a badge counting what needs attention.</p>
        </div>
    </div>
    <p>Each person connects it to <strong>their own</strong> FreeITSM account. It reads only what they see on the Watchtower page - their companies, their departments - and it cannot change anything.</p>
    <div class="help-cards cols-3">
        <div class="help-card"><strong>One person, one connection</strong><span>Nobody shares a key, so each person sees their own summary.</span></div>
        <div class="help-card"><strong>Checked every time</strong><span>Deactivate someone, take away Watchtower or stop allowing them, and their extension stops at its next refresh.</span></div>
        <div class="help-card"><strong>Read-only</strong><span>The connection can read the Watchtower summary and nothing else - not the REST API, not MCP.</span></div>
    </div>
</div>

<!-- 2. Who -->
<div class="help-section" id="who">
    <div class="help-section-header"><?php echo helpSectionNum('who'); ?>
        <div>
            <h3>Who may connect</h3>
            <p>System -&gt; Browser extension, three choices.</p>
        </div>
    </div>
    <ul>
        <li><strong>Only the people ticked below</strong> (the default) - nobody can connect until an administrator ticks them. This matches how it used to work, when an administrator handed out the keys.</li>
        <li><strong>Anyone with Watchtower access</strong> - everyone who can open Watchtower may connect their own browser.</li>
        <li><strong>Nobody</strong> - the extension is off for this install, and every connected browser stops.</li>
    </ul>
    <p>Every change is written to the system log.</p>
</div>

<!-- 3. Connect -->
<div class="help-section" id="connect">
    <div class="help-section-header"><?php echo helpSectionNum('connect'); ?>
        <div>
            <h3>Connecting a browser</h3>
            <p>One click for the person, nothing to copy.</p>
        </div>
    </div>
    <ol>
        <li>In the extension, open its settings, type the FreeITSM address and click <strong>Connect</strong>.</li>
        <li>A FreeITSM tab opens. Sign in if asked, read what the extension will be able to do, and click <strong>Allow</strong>.</li>
        <li>The tab hands the connection back to the extension, which starts showing the summary.</li>
    </ol>
    <div class="help-note"><strong>Not allowed yet?</strong> The page says so and connects nothing - ask an administrator to tick you on System -&gt; Browser extension.</div>
    <div class="help-note warn"><strong>A warning about the extension?</strong> FreeITSM names any extension that is not the published one. Only click Allow if your IT team installed it - another extension in the same browser could open the Connect page too.</div>
</div>

<!-- 4. Old keys -->
<div class="help-section" id="old-keys">
    <div class="help-section-header"><?php echo helpSectionNum('old-keys'); ?>
        <div>
            <h3>Old shared keys</h3>
            <p>Before, the extension used a key from Software -&gt; Settings -&gt; API keys - the same kind the inventory agents use.</p>
        </div>
    </div>
    <p>Those keys are moving out of the extension, because an inventory agent's key is on every PC it runs on:</p>
    <ul>
        <li><strong>A key an inventory agent has used</strong> no longer opens the extension at all. FreeITSM notices the first time an agent reports with it - usually within a day of upgrading.</li>
        <li><strong>Any other old key</strong> keeps working with the extension for 30 days after the upgrade. The extension shows the date it stops, and this page shows how many are still in use.</li>
    </ul>
    <div class="help-note ok"><strong>Inventory is not affected.</strong> The agents keep using their keys exactly as before - only the extension stops accepting them.</div>
</div>

<!-- 5. Remove -->
<div class="help-section" id="remove">
    <div class="help-section-header"><?php echo helpSectionNum('remove'); ?>
        <div>
            <h3>Removing a browser</h3>
            <p>A lost laptop, someone leaving, a browser nobody uses.</p>
        </div>
    </div>
    <p>Connected browsers lists every connection - who, which browser, when it was connected and last used. <strong>Remove</strong> stops it at its next refresh. Each person can also disconnect their own in Preferences -&gt; Browser extension.</p>
</div>

<?php require __DIR__ . '/_bottom.php'; ?>
