<?php
/** Knowledge help — documents and the self-service Help Centre (GH #177). */
$helpTopic = 'documents-help-centre';
require __DIR__ . '/_top.php';
?>

<?php helpSection('rule', t('knowledge.help_document_access.rule_heading'),
    t('knowledge.help_document_access.rule_lead')); ?>
    <p><?php echo t('knowledge.help_document_access.rule_p_1'); ?></p>
    <ol>
        <li><?php echo t('knowledge.help_document_access.rule_li_1'); ?></li>
        <li><?php echo t('knowledge.help_document_access.rule_li_2'); ?></li>
    </ol>
    <p><?php echo t('knowledge.help_document_access.rule_p_2'); ?></p>
<?php helpSectionEnd(); ?>

<?php helpSection('where', t('knowledge.help_document_access.where_heading'),
    t('knowledge.help_document_access.where_lead')); ?>
    <table>
        <thead><tr><th><?php echo t('knowledge.help_document_access.where_th_1'); ?></th><th><?php echo t('knowledge.help_document_access.where_th_2'); ?></th></tr></thead>
        <tbody>
            <tr><td><?php echo t('knowledge.help_document_access.where_td_1'); ?></td><td><?php echo t('knowledge.help_document_access.where_td_2'); ?></td></tr>
            <tr><td><?php echo t('knowledge.help_document_access.where_td_3'); ?></td><td><?php echo t('knowledge.help_document_access.where_td_4'); ?></td></tr>
            <tr><td><?php echo t('knowledge.help_document_access.where_td_5'); ?></td><td><?php echo t('knowledge.help_document_access.where_td_6'); ?></td></tr>
            <tr><td><?php echo t('knowledge.help_document_access.where_td_7'); ?></td><td><?php echo t('knowledge.help_document_access.where_td_8'); ?></td></tr>
        </tbody>
    </table>
    <div class="help-note"><?php echo t('knowledge.help_document_access.where_note_1'); ?></div>
<?php helpSectionEnd(); ?>

<?php helpSection('hide', t('knowledge.help_document_access.hide_heading'),
    t('knowledge.help_document_access.hide_lead')); ?>
    <ol>
        <li><?php echo t('knowledge.help_document_access.hide_li_1'); ?></li>
        <li><?php echo t('knowledge.help_document_access.hide_li_2'); ?></li>
        <li><?php echo t('knowledge.help_document_access.hide_li_3'); ?></li>
    </ol>
    <p><?php echo t('knowledge.help_document_access.hide_p_1'); ?></p>
    <p><?php echo t('knowledge.help_document_access.hide_p_2'); ?></p>
    <div class="help-note"><?php echo t('knowledge.help_document_access.hide_note_1'); ?></div>
<?php helpSectionEnd(); ?>

<?php helpSection('pins', t('knowledge.help_document_access.pins_heading'),
    t('knowledge.help_document_access.pins_lead')); ?>
    <p><?php echo t('knowledge.help_document_access.pins_p_1'); ?></p>
    <p><?php echo t('knowledge.help_document_access.pins_p_2'); ?></p>
<?php helpSectionEnd(); ?>

<?php helpSection('before', t('knowledge.help_document_access.before_heading'),
    t('knowledge.help_document_access.before_lead')); ?>
    <p><?php echo t('knowledge.help_document_access.before_p_1'); ?></p>
    <p><?php echo t('knowledge.help_document_access.before_p_2'); ?></p>
<?php helpSectionEnd(); ?>

<?php helpSection('audience', t('knowledge.help_document_access.audience_heading'),
    t('knowledge.help_document_access.audience_lead')); ?>
    <p><?php echo t('knowledge.help_document_access.audience_p_1'); ?></p>
    <p><?php echo t('knowledge.help_document_access.audience_p_2'); ?></p>
    <div class="help-note"><?php echo t('knowledge.help_document_access.audience_note_1'); ?></div>
<?php helpSectionEnd(); ?>

<?php helpSection('safe', t('knowledge.help_document_access.safe_heading'),
    t('knowledge.help_document_access.safe_lead')); ?>
    <ul>
        <li><?php echo t('knowledge.help_document_access.safe_li_1'); ?></li>
        <li><?php echo t('knowledge.help_document_access.safe_li_2'); ?></li>
        <li><?php echo t('knowledge.help_document_access.safe_li_3'); ?></li>
        <li><?php echo t('knowledge.help_document_access.safe_li_4'); ?></li>
    </ul>
    <div class="help-note"><?php echo t('knowledge.help_document_access.safe_note_1'); ?></div>
<?php helpSectionEnd(); ?>

<?php require __DIR__ . '/_bottom.php'; ?>
