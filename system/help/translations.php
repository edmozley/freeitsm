<?php
/**
 * System Help - Translations (GH #329).
 */
require __DIR__ . '/_init.php';
$helpSlug = 'translations';
require __DIR__ . '/_top.php';
?>

<!-- 1. Overview -->
<div class="help-section" id="overview">
    <div class="help-section-header"><?php echo helpSectionNum('overview'); ?>
        <div>
            <h3>What this page is for</h3>
            <p>FreeITSM ships in many languages, and each falls a little behind English as new screens are added: a string nobody has translated yet shows in English. This page lets you fill those gaps yourself - no programming, no access to the server. Administrators only.</p>
        </div>
    </div>
    <p>Choose a <strong>Language</strong>. The bar and the line under it say how much is translated - what came with FreeITSM, and what was uploaded here - and how many strings still show in English. The table lists each part of FreeITSM with strings missing or uploaded.</p>
</div>

<!-- 2. Filling the gaps -->
<div class="help-section" id="steps">
    <div class="help-section-header"><?php echo helpSectionNum('steps'); ?>
        <div>
            <h3>Download, translate, upload</h3>
        </div>
    </div>
    <ol>
        <li><strong>Download</strong> gives a zip: one <code>.tsv</code> file per part of FreeITSM, each line a key, a tab, then the English. A <code>README.txt</code> lists the rules and the words the language already uses, so the new strings match the rest.</li>
        <li>Replace the English after each tab - by hand, or by giving the file and the rules to an AI tool. Keep the key, the tab, every <code>{placeholder}</code>, HTML tags and line breaks.</li>
        <li><strong>Upload</strong> the files, or the zip. Every line is checked exactly as the project checks its own translations. What passes is used straight away; what does not is listed with the reason, and the rest of the file is still used. A line left in English is simply not stored.</li>
    </ol>
    <div class="help-note">Nothing in the application is changed: uploads are kept in the database and survive an upgrade. A string translated in a later FreeITSM release is still shown as you uploaded it until you remove yours.</div>
</div>

<!-- 3. Export and remove -->
<div class="help-section" id="manage">
    <div class="help-section-header"><?php echo helpSectionNum('manage'); ?>
        <div>
            <h3>Export and Remove</h3>
        </div>
    </div>
    <ul>
        <li><strong>Export</strong> gives back everything uploaded for the language, in the form the project merges - offer it at github.com/edmozley/freeitsm so everyone gets it.</li>
        <li><strong>Remove</strong> takes uploaded strings away - for the whole language, or one part from its row. Those screens go back to the shipped translation, or English.</li>
        <li>Every upload and removal is in the system log.</li>
    </ul>
</div>

<?php require __DIR__ . '/_bottom.php'; ?>
