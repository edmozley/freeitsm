<?php
/**
 * The Microsoft 365 half of system/integrations/help.php (GH #263).
 *
 * Its own file like help_msteams.php: Microsoft 365 is not a tracker, and not in the
 * integrations registry - it is the page at system/integrations/microsoft365/, which
 * shows Entra ID importing and Intune together. help.php lets it in by name.
 *
 * Included by help.php inside .help-content; the enclosing markup is that file's.
 */
?>
<!-- 1 ───────────────────────────────────────────── -->
<div class="help-section" id="overview">
    <div class="help-section-header">
        <span class="help-section-num">1</span>
        <h3><?php echo t('system.help_microsoft365.overview_heading'); ?></h3>
    </div>
    <p><?php echo t('system.help_microsoft365.overview_p_1'); ?></p>
    <ul>
        <li><?php echo t('system.help_microsoft365.overview_li_1'); ?></li>
        <li><?php echo t('system.help_microsoft365.overview_li_2'); ?></li>
    </ul>
    <p><?php echo t('system.help_microsoft365.overview_p_2'); ?></p>
</div>

<!-- 2 ───────────────────────────────────────────── -->
<div class="help-section" id="entra">
    <div class="help-section-header">
        <span class="help-section-num">2</span>
        <h3><?php echo t('system.help_microsoft365.entra_heading'); ?></h3>
    </div>
    <p><?php echo t('system.help_microsoft365.entra_p_1'); ?></p>
</div>

<!-- 3 ───────────────────────────────────────────── -->
<div class="help-section" id="connection">
    <div class="help-section-header">
        <span class="help-section-num">3</span>
        <h3><?php echo t('system.help_microsoft365.connection_heading'); ?></h3>
    </div>
    <p><?php echo t('system.help_microsoft365.connection_p_1'); ?></p>
    <p><?php echo t('system.help_microsoft365.connection_p_2'); ?></p>
</div>

<!-- 4 ───────────────────────────────────────────── -->
<div class="help-section" id="import">
    <div class="help-section-header">
        <span class="help-section-num">4</span>
        <h3><?php echo t('system.help_microsoft365.import_heading'); ?></h3>
    </div>
    <p><?php echo t('system.help_microsoft365.import_p_1'); ?></p>
    <ul>
        <li><?php echo t('system.help_microsoft365.import_li_1'); ?></li>
        <li><?php echo t('system.help_microsoft365.import_li_2'); ?></li>
        <li><?php echo t('system.help_microsoft365.import_li_3'); ?></li>
    </ul>
    <p><?php echo t('system.help_microsoft365.import_p_2'); ?></p>
</div>

<!-- 5 ───────────────────────────────────────────── -->
<div class="help-section" id="access">
    <div class="help-section-header">
        <span class="help-section-num">5</span>
        <h3><?php echo t('system.help_microsoft365.access_heading'); ?></h3>
    </div>
    <p><?php echo t('system.help_microsoft365.access_p_1'); ?></p>
    <p><?php echo t('system.help_microsoft365.access_p_2'); ?></p>
</div>

<!-- 6 ───────────────────────────────────────────── -->
<div class="help-section" id="trouble">
    <div class="help-section-header">
        <span class="help-section-num">6</span>
        <h3><?php echo t('system.help_microsoft365.trouble_heading'); ?></h3>
    </div>
    <ul>
        <li><?php echo t('system.help_microsoft365.trouble_li_1'); ?></li>
        <li><?php echo t('system.help_microsoft365.trouble_li_2'); ?></li>
        <li><?php echo t('system.help_microsoft365.trouble_li_3'); ?></li>
    </ul>
</div>
