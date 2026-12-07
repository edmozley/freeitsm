<?php
/**
 * System Help — Search.
 * Mostly a diagnostic screen, so the help is organised around the questions it
 * answers: is everything indexed, why is this document not findable, and what
 * does rebuilding actually do.
 */
require __DIR__ . '/_init.php';

$helpSlug = 'search';
require __DIR__ . '/_top.php';
?>

<!-- 1. Overview -->
<div class="help-section" id="overview">
    <div class="help-section-header"><?php echo helpSectionNum('overview'); ?>
        <div>
            <h3>What this page is for</h3>
            <p>It shows what the search index holds, and lets you rebuild it. Search in the modules and Ctrl-K needs nothing configured here. The one setting is <a href="#global-admin">Global Search</a>, off until you switch it on.</p>
        </div>
    </div>
    <div class="help-note ok"><strong>The index keeps itself up to date.</strong> A new ticket, message, note or article is indexed as it is created. You do not need to schedule anything, and you do not need to visit this page as part of normal running.</div>
    <p>Two reasons to come here: something is not turning up in search and you want to know why, or you have changed the database's own search settings and need the index rebuilt to match.</p>
</div>

<!-- 2. The index -->
<div class="help-section" id="index">
    <div class="help-section-header"><?php echo helpSectionNum('index'); ?>
        <div>
            <h3>What the index holds</h3>
            <p>Six kinds of entry, counted separately, so you can see at a glance whether a whole category is missing.</p>
        </div>
    </div>
    <div class="help-table"><table>
        <thead><tr><th>Kind of entry</th><th>Where it comes from</th></tr></thead>
        <tbody>
            <tr><td><strong>Ticket subjects</strong></td><td>the subject line of every ticket</td></tr>
            <tr><td><strong>Messages</strong></td><td>emails in and out on a ticket</td></tr>
            <tr><td><strong>Notes</strong></td><td>notes your team adds to tickets</td></tr>
            <tr><td><strong>Knowledge articles</strong></td><td>the knowledge base</td></tr>
            <tr><td><strong>Attachment text</strong></td><td>the text read out of files attached to tickets — see below</td></tr>
            <tr><td><strong>Tasks, changes, problems, contracts and projects</strong></td><td>each record's title and main text - read by <a href="#global-admin">Global Search</a>, which searches every module at once. Who may see each one is decided when you search, from the record itself, so a record moved to another company or made members-only is never shown to the wrong person, even before the index catches up.</td></tr>
        </tbody>
    </table></div>
    <p>The page also reports when the index was last updated, and how many tickets, articles and other records are <em>not</em> in it. Either <strong>"Everything is indexed. Nothing to do."</strong> or a count that tells you exactly how much a rebuild would pick up.</p>
    <div class="help-note warn"><strong>"The search index has not been created yet."</strong> The table is missing, which happens on an install that has not been through a database check since search was added. Run <a href="db-verify.php">Database Verification</a>, come back, and rebuild.</div>
</div>

<!-- 3. The minimum word length -->
<div class="help-section" id="min-word">
    <div class="help-section-header"><?php echo helpSectionNum('min-word'); ?>
        <div>
            <h3>Short words, and why some searches find nothing</h3>
            <p>This one surprises people, and it is not FreeITSM's doing.</p>
        </div>
    </div>
    <p>The page reports: <em>"Your database ignores words shorter than <strong>n</strong> letters when searching."</em> That is a MySQL/MariaDB setting, not a FreeITSM one, and the default is commonly <strong>3</strong> or <strong>4</strong>.</p>
    <div class="help-note warn"><strong>So a search for <code>VPN</code>, <code>DNS</code>, <code>SQL</code> or a two-letter site code can return nothing at all</strong> even though the words are right there in the tickets. Nothing is broken and nothing is missing from the index — the database is declining to match on a word it considers too short to be worth indexing.</div>
    <p>If your team searches for short acronyms constantly, lower the setting in your database configuration — <code>ft_min_word_len</code> on MySQL, <code>innodb_ft_min_token_size</code> for InnoDB tables — restart the database, then <strong>come back here and rebuild</strong>. The change only applies to entries indexed after it, which is exactly what the rebuild is for.</p>
    <div class="help-note"><strong>This is the one case where rebuilding is genuinely required</strong> rather than just reassuring.</div>
</div>

<!-- 4. Attachments -->
<div class="help-section" id="attachments">
    <div class="help-section-header"><?php echo helpSectionNum('attachments'); ?>
        <div>
            <h3>Attachments</h3>
            <p>Files attached to tickets are read so their contents can be searched — and the page tells you honestly which ones could not be.</p>
        </div>
    </div>
    <p>Every file is given an outcome, counted, so nobody has to guess why a particular document is not turning up:</p>
    <div class="help-table"><table>
        <thead><tr><th>Outcome</th><th>What it means</th></tr></thead>
        <tbody>
            <tr><td><strong>Text read</strong></td><td>Searchable. Nothing to do.</td></tr>
            <tr><td><strong>Text read, very long file shortened</strong></td><td>Searchable, but only the first part of a very long document was kept.</td></tr>
            <tr><td><strong>Waiting to be read</strong> / <strong>Being read now</strong></td><td>In progress. Check back.</td></tr>
            <tr><td><strong>Too large to open</strong></td><td>Beyond the size limit. Its name is still searchable; its contents are not.</td></tr>
            <tr><td><strong>Format cannot be read yet</strong></td><td>Needs a document-reading service — see below.</td></tr>
            <tr><td><strong>Could not be read</strong></td><td>Tried and failed. Usually a corrupt or password-protected file.</td></tr>
        </tbody>
    </table></div>
    <p>Below the counts, <strong>Attachments that are not searchable</strong> lists the actual files and the tickets they are on, so you can judge whether it matters to you.</p>
    <div class="help-note"><strong>Word, Excel, PowerPoint and plain text are read without any extra software.</strong> PDFs, older Office formats and scanned documents need <strong>Apache Tika</strong>, which is set up under <a href="../integrations/">Integrations</a>. Without it those files are simply listed as unreadable — search still works, it just cannot see inside them.</div>
</div>

<!-- 5. Rebuilding -->
<div class="help-section" id="rebuild">
    <div class="help-section-header"><?php echo helpSectionNum('rebuild'); ?>
        <div>
            <h3>Rebuilding</h3>
            <p>Safe, resumable, and not something to do out of habit.</p>
        </div>
    </div>
    <p><strong>Rebuild index</strong> re-reads every ticket, message, note and article, and every task, change, problem, contract and project, and writes the index again from scratch. It works in stages - tickets first, then each kind of record, then the knowledge articles and a tidy-up of entries whose record no longer exists - and reports progress as it goes (<em>"Rebuilding… 400 of 2,100 tickets"</em>, <em>"Rebuilding… Tasks: 300 indexed"</em>), finishing with a count of everything it indexed. Each stage is short, so even a very large install never runs into a time limit, and a rebuild that is interrupted simply carries on from where it got to next time.</p>
    <p>Do it when:</p>
    <ul>
        <li>You have changed the database's search settings (the section above).</li>
        <li>The page says tickets, articles or other records are not in the index - after upgrading to a release that indexes more kinds of record, it will, once.</li>
        <li>You genuinely suspect the index has drifted — results that feel stale, or a ticket you know exists that search cannot find.</li>
    </ul>
    <div class="help-note"><strong>Search keeps working while it runs.</strong> Results may be incomplete until it finishes, which on a large install takes a while — but nothing is taken away and no ticket data is touched. The index is derived; it can always be thrown away and rebuilt.</div>
</div>

<!-- 6. Global Search -->
<div class="help-section" id="global-admin">
    <div class="help-section-header"><?php echo helpSectionNum('global-admin'); ?>
        <div>
            <h3>Global Search</h3>
            <p>One search across every module, for every analyst. Off until you switch it on here.</p>
        </div>
    </div>
    <p>With <strong>Switch on Global Search for every analyst</strong> ticked and saved, analysts get a <strong>See all results</strong> row in the Ctrl-K palette (on the home page too). It opens a results page that searches the text of tickets, tasks, changes, problems, contracts, projects, knowledge articles and documents, grouped by module, across every company each analyst can access.</p>
    <p><strong>Show a search box on the home page</strong> adds a search box under the welcome text. It is off until you tick it, and can only be ticked while Global Search is on; switching Global Search off hides the box too.</p>
    <div class="help-note"><strong>Rebuild once after switching it on.</strong> Tasks, changes, problems, contracts and projects are indexed as they are saved, but ones created before this version are only added by a rebuild. The panel says so until a rebuild has finished.</div>
    <p>Nobody sees a record they could not open anyway: the module, the company and the record's own rules (members-only projects, knowledge access) are checked inside the search. The same search is available to API keys as <code>GET /api/v1/search</code>, limited by the key's permissions and companies.</p>
    <p>Documents are found through the records they are attached to: an analyst sees a document when they can open at least one of those records, in any company they have access to.</p>
    <p>What analysts see - the keywords, the results, how it differs from Ctrl-K - is in the <a href="../../search/help.php">Global Search guide</a> (the Help button on the results page).</p>
</div>

<?php require __DIR__ . '/_bottom.php'; ?>
