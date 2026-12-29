<?php
require_once __DIR__ . '/entity_links.php';

/**
 * On paper the same reader must be able to follow a decision, a failed step or a
 * workaround without opening another module. Only the optional source link needs a login.
 * Keep headings below h2 so that the report's section breaks and numbering still work.
 */
function caseReportRecord(array $record, bool $change, array $opt, string $base): void
{
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $T = fn($key, $args = []) => $e(t('case-report.' . $key, $args));
    $when = fn($utc) => $utc ? TaskEvidence::when($utc) : '-';
    $yesNo = fn($v) => $v === null ? '-' : t($v ? 'case-report.yes' : 'case-report.no');
    $fieldLabel = fn($key) => isset(ChangeRevisions::FIELDS[$key]) ? $T($key) : $e($key);
    // PR #649 review: stored codes (cab, approved, approve, all) in the words the Changes
    // screens use. A code with no label prints as stored, never as a translation key.
    $code = function (string $prefix, $value): string {
        if ($value === null || $value === '') return '-';
        $label = t('change-management.' . $prefix . $value);
        return $label === 'change-management.' . $prefix . $value ? (string)$value : $label;
    };
    $type = $change ? 'change' : 'problem';
    $id = (int)$record['id'];
    $url = $base . entityLink($type, $id);
    $fields = [
        'f_status' => $record['status_name'],
        'f_priority' => $record['priority_name'],
        'f_assigned' => $record['assigned_name'],
        'f_created' => $when($record['created_datetime']) . ' · ' . ($record['created_by_name'] ?? '-'),
        'f_updated' => $when($change ? $record['modified_datetime'] : $record['updated_datetime']),
        'linked_at' => $when($record['linked']) . ($record['linked_by'] ? ' · ' . $record['linked_by'] : ''),
    ];
    if ($change) {
        $fields += [
            'f_type_category' => trim($record['type_name'] . ' / ' . ($record['category_name'] ?? $record['category']), ' /'),
            'impact' => $record['impact_name'],
            'f_requester' => $record['requester_name'],
            'approver' => $record['approver_name'],
            'approved_at' => $when($record['approval_datetime']),
            'cab_required' => $record['cab_required'] ? $code('cab.type_', $record['cab_approval_type']) : $yesNo(false),
            'risk' => t('case-report.ratings', [
                'likelihood' => $record['likelihood_rating'], 'impact' => $record['impact_rating'],
                'score' => $record['risk_score'] ?? '-', 'level' => $record['risk_level'] ?? '-', 'policy' => $record['policy'],
            ]),
            'successful' => $yesNo($record['pir_was_successful']),
        ];
        // Planned and actual work are wall-clock values. Only audit timestamps are UTC.
        foreach (['f_work_window' => 'work', 'outage' => 'outage', 'actual' => 'pir_actual'] as $label => $prefix) {
            $suffix = $prefix === 'pir_actual' ? '' : '_datetime';
            $from = $record[$prefix . '_start' . $suffix];
            $to = $record[$prefix . '_end' . $suffix];
            if ($from || $to) $fields[$label] = t('case-report.wall_clock', ['from' => $from ?? '-', 'to' => $to ?? '-']);
        }
        if ($record['cis']) $fields['f_cis'] = implode(', ', $record['cis']);
        $textFields = ChangeRevisions::FIELDS;
    } else {
        $fields['known_error'] = $yesNo($record['is_known_error']);
        if ($record['changes']) $fields['changes_in_report'] = implode(', ', $record['changes']);
        $fields['f_closed'] = $record['closed_datetime'] ? $when($record['closed_datetime']) : t('case-report.not_closed');
        $textFields = ['description' => ['text'], 'root_cause' => ['text'], 'workaround' => ['text']];
    }
    ?>
<article class="cr-record" id="<?php echo $type . '-' . $id; ?>">
<h3><?php echo $e($record['ref'] . ' · ' . $record['title']); ?></h3>
<a class="sub" href="<?php echo $e($url); ?>"><?php echo $T('open_record'); ?></a>
<table class="kv">
    <?php foreach ($fields as $key => $value): ?>
    <tr><th><?php echo $T($key); ?></th><td><?php echo $e($value === '' ? '-' : ($value ?? '-')); ?></td></tr>
    <?php endforeach; ?>
</table>
<?php if (!empty($record['hidden_cis'])): ?><p class="notice"><?php echo $T('record_hidden_cis', ['n' => $record['hidden_cis']]); ?></p><?php endif; ?>
<?php foreach ($textFields as $key => [$format]): ?>
    <?php if (trim((string)$record[$key]) === '') continue; ?>
    <h4><?php echo $T($key); ?></h4>
    <div class="box"><?php echo CaseReport::body($record[$key], $format); ?></div>
<?php endforeach; ?>

<?php if ($change): ?>
<h4><?php echo $T('rounds'); ?></h4>
<?php if (!$record['rounds']): ?><p><?php echo $T('no_rounds'); ?></p><?php endif; ?>
<?php foreach ($record['rounds'] as $round): ?>
<div class="box">
    <strong><?php echo $T('round', ['n' => $round['round_no'], 'route' => $code('approval_panel.route_', $round['route']), 'state' => $code('approval_panel.state_', $round['state'])]); ?></strong>
    <table class="kv">
        <tr><th><?php echo $T('opened'); ?></th><td><?php echo $e($when($round['opened_at']) . ' · ' . ($round['opened_by_name'] ?? '-')); ?></td></tr>
        <tr><th><?php echo $T('decided'); ?></th><td><?php echo $e($when($round['decided_at']) . ' · ' . ($round['decided_by_name'] ?? '-')); ?></td></tr>
        <tr><th><?php echo $T('independent'); ?></th><td><?php echo $e($yesNo($round['is_independent'])); ?></td></tr>
        <?php foreach (['decision_note', 'closed_reason', 'content_hash'] as $key): ?>
        <?php if ($round[$key] !== null): ?><tr><th><?php echo $T($key); ?></th><td><?php echo nl2br($e($round[$key])); ?></td></tr><?php endif; ?>
        <?php endforeach; ?>
        <?php foreach ($round['snapshot']['revisions'] ?? [] as $field => $rev): ?>
        <tr><th><?php echo $fieldLabel($field); ?></th><td><?php echo $rev ? $T('revision', ['id' => (int)$rev]) : '-'; ?></td></tr>
        <?php endforeach; ?>
    </table>
    <?php if ($round['votes']): ?>
    <table>
        <tr><th><?php echo $T('voter'); ?></th><th><?php echo $T('vote'); ?></th><th><?php echo $T('counted'); ?></th><th><?php echo $T('current_version'); ?></th></tr>
        <?php foreach ($round['votes'] as $vote): ?>
        <tr><td><?php echo $e($vote['analyst_name'] ?? '-'); ?> · <?php echo $T($vote['is_required'] ? 'required' : 'optional'); ?><br><?php echo $e($when($vote['voted_at'])); ?></td>
            <td><?php echo $e($code('cab.', $vote['vote'])); ?><br><?php echo nl2br($e($vote['comment'])); ?></td>
            <td><?php echo $e($yesNo($vote['is_counted'])); ?></td><td><?php echo $e($yesNo($vote['was_current'])); ?>
                <?php if ($vote['content_hash']): ?><br><code class="sub"><?php echo $e($vote['content_hash']); ?></code><?php endif; ?></td></tr>
        <?php endforeach; ?>
    </table>
    <?php endif; ?>
</div>
<?php endforeach; ?>
<?php if ($record['cab']): ?>
<h4><?php echo $T('cab'); ?></h4>
<table>
    <?php foreach ($record['cab'] as $member): ?>
    <tr><th><?php echo $e($member['name'] ?? '-'); ?> · <?php echo $T($member['is_required'] ? 'required' : 'optional'); ?></th>
        <td><?php echo $e($code('cab.', $member['vote'])); ?><br><?php echo nl2br($e($member['vote_comment'])); ?></td>
        <td><?php echo $e($when($member['vote_datetime'])); ?></td></tr>
    <?php endforeach; ?>
</table>
<?php endif; ?>
<?php if ($record['checklists'] === null): ?><p class="notice warn"><?php echo $T('checklists_unavailable'); ?></p><?php endif; ?>
<?php foreach ($record['checklists'] ?? [] as $list): ?>
<h4><?php echo $T('checklist', ['title' => $list['title']]); ?>
    <?php if ($list['template_version']): ?> <?php echo $T('template_version', ['n' => $list['template_version']]); ?><?php endif; ?></h4>
<table>
    <tr><th><?php echo $T('col_step'); ?></th><th><?php echo $T('col_result'); ?></th><th><?php echo $T('col_by_when'); ?></th></tr>
    <?php foreach ($list['items'] as $item): ?>
    <tr><td><?php echo $e($item['title']); ?> · <?php echo $T($item['is_mandatory'] ? 'mandatory' : 'optional'); ?>
            <div class="sub"><?php echo nl2br($e($item['description'])); ?></div></td>
        <td><?php echo $item['result'] ? $e(t('tasks.evidence.result_' . $item['result'])) : $T('not_done'); ?>
            <div class="exception"><?php echo nl2br($e($item['exception_note'])); ?></div></td>
        <td><?php echo $e($item['answered_by_name'] ?? '-'); ?><br><?php echo $e($when($item['answered_datetime'])); ?></td></tr>
    <?php endforeach; ?>
</table>
<?php endforeach; ?>
<?php endif; ?>

<?php if ($record['comments']): ?>
<h4><?php echo $T($change ? 'comments' : 'section_notes'); ?></h4>
<?php foreach ($record['comments'] as $entry): ?>
<div class="box">
    <div class="msg-head"><?php echo $e($entry['author'] ?? '-'); ?> · <?php echo $e($when($entry['created_datetime'])); ?>
        <?php if ($entry['is_internal']): ?><span class="tag internal"><?php echo $T('note_internal'); ?></span><?php endif; ?></div>
    <?php echo CaseReport::body($entry['body'], 'text'); ?>
</div>
<?php endforeach; ?>
<?php endif; ?>

<?php if (in_array('history', $opt['sections'], true)): ?>
<h4><?php echo $T('section_history'); ?></h4>
<?php if (!$record['history']): ?><p><?php echo $T('none'); ?></p><?php endif; ?>
<?php if ($record['history']): ?>
<table>
    <tr><th><?php echo $T('col_when'); ?></th><th><?php echo $T('col_who'); ?></th><th><?php echo $T('col_change'); ?></th></tr>
    <?php foreach ($record['history'] as $event): ?>
    <tr><td class="sub"><?php echo $e($when($event['created_datetime'])); ?></td><td><?php echo $e($event['author'] ?? '-'); ?></td>
        <td><strong><?php echo $e(trim($event['action_type'] . ' ' . $event['field_name'])); ?></strong><br>
            <?php echo !empty($event['withheld']) ? $T('withheld') : caseReportChange($event['old_value'], $event['new_value']); ?></td></tr>
    <?php endforeach; ?>
</table>
<?php endif; ?>
<?php foreach ($record['revisions'] ?? [] as $rev): ?>
<div class="box">
    <div class="msg-head"><strong><?php echo $T('revision', ['id' => $rev['id']]); ?></strong> ·
        <?php echo $rev['field_key'] === 'comment' ? $T('deleted_comment') : $fieldLabel($rev['field_key']); ?> ·
        <?php echo $rev['is_baseline'] ? $T('baseline') : $e($rev['editor'] ?? '-'); ?> · <?php echo $e($when($rev['created_datetime'])); ?>
        <div class="sub"><?php echo $T('col_fingerprint'); ?> <code><?php echo $e($rev['content_hash']); ?></code></div></div>
    <?php echo CaseReport::body($rev['content'], $rev['content_format']); ?>
</div>
<?php endforeach; ?>
<?php endif; ?>
</article>
<?php
}
