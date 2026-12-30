<?php
/**
 * System Help — Preferences.
 */
require __DIR__ . '/_init.php';
$helpSlug = 'preferences';
require __DIR__ . '/_top.php';
?>
<!-- 1. Overview -->
<div class="help-section" id="overview">
    <div class="help-section-header"><?php echo helpSectionNum('overview'); ?>
        <div>
            <h3><?php echo t('system.help_preferences.overview_heading'); ?></h3>
            <p><?php echo t('system.help_preferences.overview_p_1'); ?></p>
        </div>
    </div>
    <p><?php echo t('system.help_preferences.overview_p_2'); ?></p>
    <div class="help-note"><?php echo t('system.help_preferences.overview_note_1'); ?></div>
</div>

<!-- 2. Language -->
<div class="help-section" id="language">
    <div class="help-section-header"><?php echo helpSectionNum('language'); ?>
        <div>
            <h3><?php echo t('system.help_preferences.language_heading'); ?></h3>
            <p><?php echo t('system.help_preferences.language_p_1'); ?></p>
        </div>
    </div>
    <p><?php echo t('system.help_preferences.language_p_2'); ?></p>
</div>

<!-- Coming back to a module (GH #376) -->
<div class="help-section" id="module-sections">
    <div class="help-section-header"><?php echo helpSectionNum('module-sections'); ?>
        <div>
            <h3><?php echo t('system.help_preferences.module_sections_heading'); ?></h3>
            <p><?php echo t('system.help_preferences.module_sections_p_1'); ?></p>
        </div>
    </div>
    <p><?php echo t('system.help_preferences.module_sections_p_2'); ?></p>
</div>

<!-- Record previews on hover (discussion #459) -->
<div class="help-section" id="record-previews">
    <div class="help-section-header"><?php echo helpSectionNum('record-previews'); ?>
        <div>
            <h3><?php echo t('system.help_preferences.record_previews_heading'); ?></h3>
            <p><?php echo t('system.help_preferences.record_previews_p_1'); ?></p>
        </div>
    </div>
    <p><?php echo t('system.help_preferences.record_previews_p_2'); ?></p>
    <p><?php echo t('system.help_preferences.record_previews_p_3'); ?></p>
</div>

<!-- Module order (GH #187) -->
<div class="help-section" id="module-order">
    <div class="help-section-header"><?php echo helpSectionNum('module-order'); ?>
        <div>
            <h3><?php echo t('system.help_preferences.module_order_heading'); ?></h3>
            <p><?php echo t('system.help_preferences.module_order_p_1'); ?></p>
        </div>
    </div>
    <p><?php echo t('system.help_preferences.module_order_p_2'); ?></p>
    <ul>
        <li><?php echo t('system.help_preferences.module_order_li_1'); ?></li>
        <li><?php echo t('system.help_preferences.module_order_li_2'); ?></li>
        <li><?php echo t('system.help_preferences.module_order_li_3'); ?></li>
        <li><?php echo t('system.help_preferences.module_order_li_4'); ?></li>
        <li><?php echo t('system.help_preferences.module_order_li_5'); ?></li>
    </ul>
</div>

<!-- Settings pages: Tabs or One page (GH #399) -->
<div class="help-section" id="settings-view">
    <div class="help-section-header"><?php echo helpSectionNum('settings-view'); ?>
        <div>
            <h3><?php echo t('system.help_preferences.settings_view_heading'); ?></h3>
            <p><?php echo t('system.help_preferences.settings_view_p_1'); ?></p>
        </div>
    </div>
    <ul>
        <li><?php echo t('system.help_preferences.settings_view_li_1'); ?></li>
        <li><?php echo t('system.help_preferences.settings_view_li_2'); ?></li>
        <li><?php echo t('system.help_preferences.settings_view_li_3'); ?></li>
        <li><?php echo t('system.help_preferences.settings_view_li_4'); ?></li>
    </ul>
</div>

<!-- Money (GH #189) -->
<div class="help-section" id="money">
    <div class="help-section-header"><?php echo helpSectionNum('money'); ?>
        <div>
            <h3><?php echo t('system.help_preferences.money_heading'); ?></h3>
            <p><?php echo t('system.help_preferences.money_p_1'); ?></p>
        </div>
    </div>
    <p><?php echo t('system.help_preferences.money_p_2'); ?></p>
    <p><?php echo t('system.help_preferences.money_p_3'); ?></p>
</div>

<!-- 3. Toasts -->
<div class="help-section" id="toasts">
    <div class="help-section-header"><?php echo helpSectionNum('toasts'); ?>
        <div>
            <h3><?php echo t('system.help_preferences.toasts_heading'); ?></h3>
            <p><?php echo t('system.help_preferences.toasts_p_1'); ?></p>
        </div>
    </div>
    <div class="help-cards">
        <div class="help-card">
            <h4><?php echo t('system.help_preferences.toasts_subheading_1'); ?></h4>
            <p><?php echo t('system.help_preferences.toasts_p_2'); ?></p>
        </div>
        <div class="help-card">
            <h4><?php echo t('system.help_preferences.toasts_subheading_2'); ?></h4>
            <p><?php echo t('system.help_preferences.toasts_p_3'); ?></p>
        </div>
    </div>
    <div class="help-note"><?php echo t('system.help_preferences.toasts_note_1'); ?></div>
</div>

<!-- The notification bell (Notifications tab) -->
<div class="help-section" id="bell">
    <div class="help-section-header"><?php echo helpSectionNum('bell'); ?>
        <div>
            <h3><?php echo t('system.help_preferences.bell_heading'); ?></h3>
            <p><?php echo t('system.help_preferences.bell_p_1'); ?></p>
        </div>
    </div>
    <div class="help-cards">
        <div class="help-card">
            <h4><?php echo t('system.help_preferences.bell_subheading_1'); ?></h4>
            <p><?php echo t('system.help_preferences.bell_p_2'); ?></p>
        </div>
        <div class="help-card">
            <h4><?php echo t('system.help_preferences.bell_subheading_2'); ?></h4>
            <p><?php echo t('system.help_preferences.bell_p_3'); ?></p>
        </div>
        <div class="help-card">
            <h4><?php echo t('system.help_preferences.bell_subheading_3'); ?></h4>
            <p><?php echo t('system.help_preferences.bell_p_4'); ?></p>
            <p><?php echo t('system.help_preferences.bell_p_5'); ?></p>
        </div>
        <?php /* GH #365: the bell's (i) panel. */ ?>
        <div class="help-card">
            <h4><?php echo t('system.help_preferences.bell_subheading_4'); ?></h4>
            <p><?php echo t('system.help_preferences.bell_p_6'); ?></p>
            <p><?php echo t('system.help_preferences.bell_p_7'); ?></p>
        </div>
        <div class="help-card">
            <h4><?php echo t('system.help_preferences.bell_subheading_5'); ?></h4>
            <p><?php echo t('system.help_preferences.bell_p_8'); ?></p>
            <p><?php echo t('system.help_preferences.bell_p_9'); ?></p>
        </div>
        <div class="help-card">
            <h4><?php echo t('system.help_preferences.bell_subheading_6'); ?></h4>
            <p><?php echo t('system.help_preferences.bell_p_10'); ?></p>
        </div>
    </div>
    <div class="help-note"><?php echo t('system.help_preferences.bell_note_1'); ?></div>
</div>

<!-- 4. Left panels -->
<div class="help-section" id="panels">
    <div class="help-section-header"><?php echo helpSectionNum('panels'); ?>
        <div>
            <h3><?php echo t('system.help_preferences.panels_heading'); ?></h3>
            <p><?php echo t('system.help_preferences.panels_p_1'); ?></p>
        </div>
    </div>
    <p><?php echo t('system.help_preferences.panels_p_2'); ?></p>
    <ul>
        <li><?php echo t('system.help_preferences.panels_li_1'); ?></li>
        <li><?php echo t('system.help_preferences.panels_li_2'); ?></li>
    </ul>
    <p><?php echo t('system.help_preferences.panels_p_3'); ?></p>
    <div class="help-note"><?php echo t('system.help_preferences.panels_note_1'); ?></div>
</div>

<!-- 5. Display options -->
<div class="help-section" id="display">
    <div class="help-section-header"><?php echo helpSectionNum('display'); ?>
        <div>
            <h3><?php echo t('system.help_preferences.display_heading'); ?></h3>
            <p><?php echo t('system.help_preferences.display_p_1'); ?></p>
        </div>
    </div>
    <div class="help-cards">
        <div class="help-card">
            <h4><?php echo t('system.help_preferences.display_subheading_1'); ?></h4>
            <p><?php echo t('system.help_preferences.display_p_2'); ?></p>
        </div>
        <div class="help-card">
            <h4><?php echo t('system.help_preferences.display_subheading_2'); ?></h4>
            <p><?php echo t('system.help_preferences.display_p_3'); ?></p>
            <p><?php echo t('system.help_preferences.display_p_4'); ?></p>
            <p><?php echo t('system.help_preferences.display_p_5'); ?></p>
        </div>
        <div class="help-card">
            <h4><?php echo t('system.help_preferences.display_subheading_3'); ?></h4>
            <p><?php echo t('system.help_preferences.display_p_6'); ?></p>
            <p><?php echo t('system.help_preferences.display_p_7'); ?></p>
        </div>
        <?php /* Discussion #487 */ ?>
        <div class="help-card">
            <h4><?php echo t('system.help_preferences.display_subheading_4'); ?></h4>
            <p><?php echo t('system.help_preferences.display_p_8'); ?></p>
        </div>
        <div class="help-card">
            <h4><?php echo t('system.help_preferences.display_subheading_5'); ?></h4>
            <p><?php echo t('system.help_preferences.display_p_9'); ?></p>
        </div>
        <?php /* GH #409 */ ?>
        <div class="help-card">
            <h4><?php echo t('system.help_preferences.display_subheading_6'); ?></h4>
            <p><?php echo t('system.help_preferences.display_p_10'); ?></p>
            <p><?php echo t('system.help_preferences.display_p_11'); ?></p>
        </div>
        <?php /* Discussion #388 */ ?>
        <div class="help-card">
            <h4><?php echo t('system.help_preferences.display_subheading_7'); ?></h4>
            <p><?php echo t('system.help_preferences.display_p_12'); ?></p>
        </div>
        <div class="help-card">
            <h4><?php echo t('system.help_preferences.display_subheading_8'); ?></h4>
            <p><?php echo t('system.help_preferences.display_p_13'); ?></p>
        </div>
    </div>
</div>

<!-- Tasks -->
<div class="help-section" id="tasks">
    <div class="help-section-header"><?php echo helpSectionNum('tasks'); ?>
        <div>
            <h3><?php echo t('system.help_preferences.tasks_heading'); ?></h3>
            <p><?php echo t('system.help_preferences.tasks_p_1'); ?></p>
        </div>
    </div>
    <div class="help-cards">
        <div class="help-card">
            <h4><?php echo t('system.help_preferences.tasks_subheading_1'); ?></h4>
            <p><?php echo t('system.help_preferences.tasks_p_2'); ?></p>
            <p><?php echo t('system.help_preferences.tasks_p_3'); ?></p>
        </div>
        <div class="help-card">
            <h4><?php echo t('system.help_preferences.tasks_subheading_2'); ?></h4>
            <p><?php echo t('system.help_preferences.tasks_p_4'); ?></p>
        </div>
        <div class="help-card">
            <h4><?php echo t('system.help_preferences.tasks_subheading_3'); ?></h4>
            <p><?php echo t('system.help_preferences.tasks_p_5'); ?></p>
        </div>
        <div class="help-card">
            <h4><?php echo t('system.help_preferences.tasks_subheading_4'); ?></h4>
            <p><?php echo t('system.help_preferences.tasks_p_6'); ?></p>
        </div>
    </div>
</div>

<!-- My work calendar -->
<div class="help-section" id="workcal">
    <div class="help-section-header"><?php echo helpSectionNum('workcal'); ?>
        <div>
            <h3><?php echo t('system.help_preferences.workcal_heading'); ?></h3>
            <p><?php echo t('system.help_preferences.workcal_p_1'); ?></p>
        </div>
    </div>
    <div class="help-cards">
        <div class="help-card">
            <h4><?php echo t('system.help_preferences.workcal_subheading_1'); ?></h4>
            <p><?php echo t('system.help_preferences.workcal_p_2'); ?></p>
        </div>
        <div class="help-card">
            <h4><?php echo t('system.help_preferences.workcal_subheading_2'); ?></h4>
            <p><?php echo t('system.help_preferences.workcal_p_3'); ?></p>
        </div>
        <div class="help-card">
            <h4><?php echo t('system.help_preferences.workcal_subheading_3'); ?></h4>
            <p><?php echo t('system.help_preferences.workcal_p_4'); ?></p>
        </div>
    </div>
    <p><?php echo t('system.help_preferences.workcal_p_5'); ?></p>
</div>

<!-- Links (discussion #599) -->
<div class="help-section" id="links">
    <div class="help-section-header"><?php echo helpSectionNum('links'); ?>
        <div>
            <h3><?php echo t('system.help_preferences.links_heading'); ?></h3>
            <p><?php echo t('system.help_preferences.links_p_1'); ?></p>
        </div>
    </div>
    <ul>
        <li><?php echo t('system.help_preferences.links_li_1'); ?></li>
        <li><?php echo t('system.help_preferences.links_li_2'); ?></li>
    </ul>
    <p><?php echo t('system.help_preferences.links_p_2'); ?></p>
</div>

<?php require __DIR__ . '/_bottom.php'; ?>
