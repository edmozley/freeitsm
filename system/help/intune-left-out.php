<?php
/**
 * System Help - Assets whose Intune device is left out (GH #512).
 */
require __DIR__ . '/_init.php';
$helpSlug = 'intune-left-out';
require __DIR__ . '/_top.php';
?>

<!-- 1. Overview -->
<div class="help-section" id="overview">
    <div class="help-section-header"><?php echo helpSectionNum('overview'); ?>
        <div>
            <h3>What this list is</h3>
            <p>Every asset whose Intune device <strong>was imported before</strong> but that the Intune import <strong>now leaves out</strong>, because its owner in Intune is not one of the kinds ticked under <strong>Devices to import</strong>.</p>
        </div>
    </div>
    <p>It is in <strong>System &rarr; Maintenance</strong>, whose card says how many there are. The list only reads: open an asset to see its <strong>Intune</strong> tab, which says the same and shows the details from the last time it was imported.</p>
</div>

<!-- 2. The filter -->
<div class="help-section" id="filter">
    <div class="help-section-header"><?php echo helpSectionNum('filter'); ?>
        <div>
            <h3>The filter</h3>
        </div>
    </div>
    <p>Intune holds every device enrolled in your tenant - company laptops, but also the phones and tablets people own themselves and enrol for email (BYOD). Under <strong>System &rarr; Integrations &rarr; Microsoft 365 &rarr; Intune &rarr; Import &rarr; Devices</strong>, <strong>Devices to import</strong> has a tick for each owner Intune reports:</p>
    <ul>
        <li><strong>Company-owned</strong></li>
        <li><strong>Personal</strong> - untick this to keep people's own devices out.</li>
        <li><strong>Owner not known</strong> - Intune has not been told who owns it.</li>
    </ul>
    <p>All three are ticked until you change them, so every device is imported as before. A device left out is never added as an asset.</p>
</div>

<!-- 3. Devices imported before -->
<div class="help-section" id="before">
    <div class="help-section-header"><?php echo helpSectionNum('before'); ?>
        <div>
            <h3>Devices imported before</h3>
        </div>
    </div>
    <p>When you untick a kind, devices of that kind that were imported earlier are <strong>not deleted</strong>, and nothing about their assets changes. Each sync leaves them as they were, and their assets are listed here to be checked.</p>
    <ul>
        <li><strong>It should not be here</strong> - retire the asset, or delete it if it was never really yours.</li>
        <li><strong>It should be imported after all</strong> - tick its kind again, or correct its owner in Intune. The next sync imports it again and it leaves this list by itself.</li>
    </ul>
    <div class="help-note"><strong>An asset with another device that is still imported is not listed</strong> - it is still a device the filter keeps.</div>
</div>

<?php require __DIR__ . '/_bottom.php'; ?>
