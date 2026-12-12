<?php
/**
 * System Help - Security overview (6.6.0).
 */
require __DIR__ . '/_init.php';
$helpSlug = 'security-overview';
require __DIR__ . '/_top.php';
?>

<!-- 1. Overview -->
<div class="help-section" id="overview">
    <div class="help-section-header"><?php echo helpSectionNum('overview'); ?>
        <div>
            <h3>What this page is for</h3>
            <p>Someone outside your team can reach FreeITSM in more ways than the sign-in page: the self-service portal, API keys, AI apps over MCP, inventory agents, calendar feeds, survey links, web chat, messaging channels and more. <strong>System &rarr; Security overview</strong> lists every one of them on one page - whether it is on, what protects it right now, and where its activity is recorded.</p>
        </div>
    </div>
    <p>It is <strong>read only</strong>. Every row has a <strong>Settings</strong> link to where that way in is set up, and a <strong>Log</strong> link where one exists. Only administrators can open it.</p>
    <div class="help-note"><strong>Kept complete by a test.</strong> Every part of FreeITSM that can be reached without signing in must appear here: a check that runs on every change refuses a new one that is not listed.</div>
</div>

<!-- 2. Reading a row -->
<div class="help-section" id="reading">
    <div class="help-section-header"><?php echo helpSectionNum('reading'); ?>
        <div>
            <h3>Reading a row</h3>
            <p>Each way in has three parts:</p>
        </div>
    </div>
    <ul>
        <li><strong>Always there, On or Off.</strong> <em>Always there</em> means it is FreeITSM's front door and cannot be switched off (the sign-in pages). <em>On</em> means something is set up that someone outside could use - an active key, a channel, a link that still works. <em>Off</em> means nothing is.</li>
        <li><strong>Now</strong> - the facts, counted when the page opens: how many keys, how many act as an administrator, how many links are still open.</li>
        <li><strong>Protected by</strong> - what stands in the way, as it is configured right now: lockout, IP bans, MFA, hashed keys, secret links that expire, signatures checked on messages.</li>
    </ul>
    <p>The figures at the top count the ways in that are switched on, the rows worth a second look, and the addresses banned right now.</p>
</div>

<!-- 3. Amber -->
<div class="help-section" id="amber">
    <div class="help-section-header"><?php echo helpSectionNum('amber'); ?>
        <div>
            <h3>Worth a second look</h3>
            <p>An amber line points at something you may want to change - an administrator without MFA, an API key acting as an administrator that works from any address, an LDAP directory sending passwords without encryption, a chat widget that works on any website. It is not necessarily wrong; each line says why it is there. Where it is about particular people or things, it <strong>names them</strong> - the first ten, then how many more - each linking straight to where you would fix it (an administrator's own record, the directory, the API keys). Secret links, tokens and keys are never shown, only names.</p>
        </div>
    </div>
</div>

<!-- 4. Bans -->
<div class="help-section" id="bans">
    <div class="help-section-header"><?php echo helpSectionNum('bans'); ?>
        <div>
            <h3>Banned right now</h3>
            <p>FreeITSM bans an address that keeps guessing, in three places, each with its own rules:</p>
        </div>
    </div>
    <ul>
        <li><strong>Analyst sign-in</strong> and <strong>portal sign-in</strong> - an address trying accounts that do not exist, or locked ones, is banned for 24 hours, sooner each time it happens again. Set in <a href="security.php#ipban">System &rarr; Security &rarr; IP ban</a>; the two sign-ins count separately.</li>
        <li><strong>API, MCP and MCP sign-in</strong> - an address sending bad keys or guessing at sign-in is refused for a while and administrators are told. Set in <a href="api.php#threats">System &rarr; API &rarr; Threat protection</a>.</li>
    </ul>
    <p>The table lists every address banned at this moment, by which ban, and until when.</p>
</div>

<!-- 5. Logs -->
<div class="help-section" id="logs">
    <div class="help-section-header"><?php echo helpSectionNum('logs'); ?>
        <div>
            <h3>Where activity is logged</h3>
        </div>
    </div>
    <ul>
        <li><strong>Sign-ins</strong> - analyst and portal, successful and failed - in <strong>Reporting &rarr; Logs &rarr; User logins</strong>. Portal sign-ins carry a <em>Portal</em> tag.</li>
        <li><strong>API and MCP calls</strong> - the <strong>Activity</strong> tab of System &rarr; API (never what was sent or returned); refusals and alerts on its <strong>Threat protection</strong> tab.</li>
        <li><strong>Portal sign-ups</strong> - the registrations record on System &rarr; Security.</li>
        <li><strong>Survey answers</strong> - Tickets &rarr; CSAT. <strong>Background jobs</strong> - Reporting &rarr; Logs &rarr; Background jobs.</li>
    </ul>
    <p>A row with no <strong>Log</strong> link has no activity log of its own - its <strong>Now</strong> facts are the record.</p>
</div>

<?php require __DIR__ . '/_bottom.php'; ?>
