<?php
/** Forms help — approving catalogue requests: a person, a team (GH #220), steps and chains (GH #160). */
$helpTopic = 'approvals';
require __DIR__ . '/_top.php';
?>

<?php helpSection('setting', t('forms.help_approvals.setting_heading'),
    t('forms.help_approvals.setting_lead')); ?>
    <p><?php echo t('forms.help_approvals.setting_p_1'); ?></p>
    <p><?php echo t('forms.help_approvals.setting_p_2'); ?></p>
    <div class="help-note"><?php echo t('forms.help_approvals.setting_note_1'); ?></div>
<?php helpSectionEnd(); ?>

<?php helpSection('person', t('forms.help_approvals.person_heading'),
    t('forms.help_approvals.person_lead')); ?>
    <p><?php echo t('forms.help_approvals.person_p_1'); ?></p>
    <p><?php echo t('forms.help_approvals.person_p_2'); ?></p>
<?php helpSectionEnd(); ?>

<?php helpSection('team', t('forms.help_approvals.team_heading'),
    t('forms.help_approvals.team_lead')); ?>
    <p><?php echo t('forms.help_approvals.team_p_1'); ?></p>
    <ul>
        <li><?php echo t('forms.help_approvals.team_li_1'); ?></li>
        <li><?php echo t('forms.help_approvals.team_li_2'); ?></li>
    </ul>
    <p><?php echo t('forms.help_approvals.team_p_2'); ?></p>
    <p><?php echo t('forms.help_approvals.team_p_3'); ?></p>
    <div class="help-note"><?php echo t('forms.help_approvals.team_note_1'); ?></div>
<?php helpSectionEnd(); ?>

<?php helpSection('steps', t('forms.help_approvals.steps_heading'),
    t('forms.help_approvals.steps_lead')); ?>
    <p><?php echo t('forms.help_approvals.steps_p_1'); ?></p>
    <ul>
        <li><?php echo t('forms.help_approvals.steps_li_1'); ?></li>
        <li><?php echo t('forms.help_approvals.steps_li_2'); ?></li>
        <li><?php echo t('forms.help_approvals.steps_li_3'); ?></li>
        <li><?php echo t('forms.help_approvals.steps_li_4'); ?></li>
    </ul>
    <p><?php echo t('forms.help_approvals.steps_p_2'); ?></p>
    <div class="help-note"><?php echo t('forms.help_approvals.steps_note_1'); ?></div>
    <p><?php echo t('forms.help_approvals.steps_p_3'); ?></p>
<?php helpSectionEnd(); ?>

<?php helpSection('people', t('forms.help_approvals.people_heading'),
    t('forms.help_approvals.people_lead')); ?>
    <p><?php echo t('forms.help_approvals.people_p_1'); ?></p>
    <ul>
        <li><?php echo t('forms.help_approvals.people_li_1'); ?></li>
        <li><?php echo t('forms.help_approvals.people_li_2'); ?></li>
        <li><?php echo t('forms.help_approvals.people_li_3'); ?></li>
    </ul>
    <p><?php echo t('forms.help_approvals.people_p_2'); ?></p>
    <ul>
        <li><?php echo t('forms.help_approvals.people_li_4'); ?></li>
        <li><?php echo t('forms.help_approvals.people_li_5'); ?></li>
        <li><?php echo t('forms.help_approvals.people_li_6'); ?></li>
        <li><?php echo t('forms.help_approvals.people_li_7'); ?></li>
        <li><?php echo t('forms.help_approvals.people_li_8'); ?></li>
    </ul>
    <p><?php echo t('forms.help_approvals.people_p_3'); ?></p>
    <div class="help-note"><?php echo t('forms.help_approvals.people_note_1'); ?></div>
    <p><?php echo t('forms.help_approvals.people_p_4'); ?></p>
<?php helpSectionEnd(); ?>

<?php helpSection('nobody', t('forms.help_approvals.nobody_heading'),
    t('forms.help_approvals.nobody_lead')); ?>
    <p><?php echo t('forms.help_approvals.nobody_p_1'); ?></p>
    <p><?php echo t('forms.help_approvals.nobody_p_2'); ?></p>
<?php helpSectionEnd(); ?>

<?php helpSection('chains', t('forms.help_approvals.chains_heading'),
    t('forms.help_approvals.chains_lead')); ?>
    <p><?php echo t('forms.help_approvals.chains_p_1'); ?></p>
    <p><?php echo t('forms.help_approvals.chains_p_2'); ?></p>
    <p><?php echo t('forms.help_approvals.chains_p_3'); ?></p>
<?php helpSectionEnd(); ?>

<?php helpSection('inbox', t('forms.help_approvals.inbox_heading'),
    t('forms.help_approvals.inbox_lead')); ?>
    <p><?php echo t('forms.help_approvals.inbox_p_1'); ?></p>
    <p><?php echo t('forms.help_approvals.inbox_p_2'); ?></p>
<?php helpSectionEnd(); ?>

<?php helpSection('edit', t('forms.help_approvals.edit_heading'),
    t('forms.help_approvals.edit_lead')); ?>
    <p><?php echo t('forms.help_approvals.edit_p_1'); ?></p>
    <p><?php echo t('forms.help_approvals.edit_p_2'); ?></p>
    <p><?php echo t('forms.help_approvals.edit_p_3'); ?></p>
    <p><?php echo t('forms.help_approvals.edit_p_4'); ?></p>
<?php helpSectionEnd(); ?>
<?php helpSection('admins', t('forms.help_approvals.admins_heading'),
    t('forms.help_approvals.admins_lead')); ?>
    <p><?php echo t('forms.help_approvals.admins_p_1'); ?></p>
    <p><?php echo t('forms.help_approvals.admins_p_2'); ?></p>
    <p><?php echo t('forms.help_approvals.admins_p_3'); ?></p>
    <p><?php echo t('forms.help_approvals.admins_p_4'); ?></p>
    <p><?php echo t('forms.help_approvals.admins_p_5'); ?></p>
<?php helpSectionEnd(); ?>

<?php require __DIR__ . '/_bottom.php'; ?>
