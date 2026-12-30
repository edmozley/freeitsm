<?php
/**
 * Evidence export for one change (#180 Part 2 §6): a server-rendered, printable page
 * (print to PDF from the browser) holding everything an auditor asks for -
 *
 *   1. the change as it stands, every field;
 *   2. every approval round: route, state, who decided and when, whether it was
 *      independent, each vote with whether it counted and whether it was cast against
 *      the current version, and - for a pre-authorised change - the template version
 *      that approved it, in full;
 *   3. every saved version of every long-text field, in full, oldest first, with the
 *      baseline labelled "as found when history began";
 *   4. the whole audit trail and every comment, including deleted ones;
 *   5. the attachments by name, size, uploader, time and sha256.
 *
 * WHY SERVER-RENDERED: an evidence pack can run to hundreds of pages of revisions, and it
 * must be the same document whoever produces it. The server decides what goes in; the
 * browser only prints it. Times are UTC and say so - evidence must not depend on the
 * reader's time zone.
 *
 * WHO: anybody who can read the change - module access (Full or Read only) and the
 * change's company. Taking a copy of the evidence is itself written to the audit trail.
 *
 * TRAP: every stored text is author-written. It is printed through sanitiseUserHtml() or
 * escaped - never echoed raw.
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/tenancy.php';
require_once '../includes/html_sanitise.php';
require_once '../includes/changes/approvals.php';
require_once '../includes/changes/revisions.php';
require_once '../includes/changes/templates.php';
require_once '../includes/changes/risk_policy.php';

if (!isset($_SESSION['analyst_id'])) {
    header('Location: ../auth/login.php');
    exit;
}
requireModuleAccess('changes');
I18n::initFromSession();

$conn = connectToDatabase();
$me = (int)$_SESSION['analyst_id'];
$changeId = (int)($_GET['id'] ?? 0);
if (!$changeId || !analystCanAccessChange($conn, $me, $changeId)) {
    http_response_code(404);
    echo '<!doctype html><meta charset="utf-8"><p>' . htmlspecialchars(t('change-management.evidence.not_found')) . '</p>';
    exit;
}

$s = $conn->prepare(
    "SELECT c.*, ct.name AS type_name, cs.name AS status_name, cs.stage AS status_stage, cp.name AS priority_name,
            ci.name AS impact_name, cc.name AS category_name, rq.full_name AS requester_name, asg.full_name AS assigned_name,
            ap.full_name AS approver_name, cb.full_name AS created_by_name
       FROM changes c
       LEFT JOIN change_types ct ON ct.id = c.change_type_id
       LEFT JOIN change_statuses cs ON cs.id = c.status_id
       LEFT JOIN change_priorities cp ON cp.id = c.priority_id
       LEFT JOIN change_impacts ci ON ci.id = c.impact_id
       LEFT JOIN change_categories cc ON cc.id = c.category_id
       LEFT JOIN analysts rq ON rq.id = c.requester_id
       LEFT JOIN analysts asg ON asg.id = c.assigned_to_id
       LEFT JOIN analysts ap ON ap.id = c.approver_id
       LEFT JOIN analysts cb ON cb.id = c.created_by_id
      WHERE c.id = ?"
);
$s->execute([$changeId]);
$c = $s->fetch(PDO::FETCH_ASSOC);

// Who took a copy of the evidence is part of the evidence.
$meName = (string)($conn->query("SELECT full_name FROM analysts WHERE id = {$me}")->fetchColumn() ?: 'Unknown');
$conn->prepare("INSERT INTO change_audit (change_id, analyst_id, action_type, field_name, old_value, new_value, created_datetime)
                VALUES (?, ?, 'evidence_export', 'Evidence', NULL, ?, UTC_TIMESTAMP())")
     ->execute([$changeId, $me, 'Exported by ' . $meName]);

$rounds = changeApprovalRounds($conn, $changeId);
$revisions = $conn->prepare(
    "SELECT r.*, a.full_name AS editor_name FROM change_text_revisions r LEFT JOIN analysts a ON a.id = r.editor_id
      WHERE r.change_id = ? ORDER BY r.field_key, r.id"
);
$revisions->execute([$changeId]);
$revisions = $revisions->fetchAll(PDO::FETCH_ASSOC);
$audit = $conn->prepare(
    "SELECT a.*, an.full_name AS analyst_name FROM change_audit a LEFT JOIN analysts an ON an.id = a.analyst_id
      WHERE a.change_id = ? ORDER BY a.created_datetime, a.id"
);
$audit->execute([$changeId]);
$audit = $audit->fetchAll(PDO::FETCH_ASSOC);
$comments = $conn->prepare(
    "SELECT cm.*, an.full_name AS analyst_name FROM change_comments cm LEFT JOIN analysts an ON an.id = cm.analyst_id
      WHERE cm.change_id = ? ORDER BY cm.created_datetime"
);
$comments->execute([$changeId]);
$comments = $comments->fetchAll(PDO::FETCH_ASSOC);
$attachments = $conn->prepare(
    "SELECT at.*, an.full_name AS uploader FROM change_attachments at LEFT JOIN analysts an ON an.id = at.uploaded_by_id
      WHERE at.change_id = ? ORDER BY at.uploaded_datetime"
);
$attachments->execute([$changeId]);
$attachments = $attachments->fetchAll(PDO::FETCH_ASSOC);

$e = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$word = fn($key, $args = []) => $e(t('change-management.evidence.' . $key, $args));
$utc = fn($v) => $v ? $e(substr((string)$v, 0, 16)) . ' UTC' : '-';
$rich = function ($html, string $format = 'html') use ($e, $word) {
    if ($html === null || $html === '') return '<em>' . $word('empty') . '</em>';
    return $format === 'html' ? sanitiseUserHtml((string)$html) : nl2br($e($html));
};
$ref = 'CHG-' . str_pad((string)$changeId, 4, '0', STR_PAD_LEFT);
// TRAP: a field added to ChangeRevisions::FIELDS before its translation exists
// must print its own label, never the raw key - t() hands back the key when it
// finds nothing (PR #663 review, 2026-12-30).
$fieldLabel = function ($k) {
    if (!isset(ChangeRevisions::FIELDS[$k]) && $k !== 'comment') return $k;
    $key = 'change-management.evidence.field_' . $k;
    $text = t($key);
    return ($text === $key && isset(ChangeRevisions::FIELDS[$k][1])) ? ChangeRevisions::FIELDS[$k][1] : $text;
};
?><!doctype html>
<html lang="<?php echo htmlspecialchars(class_exists('I18n') ? I18n::getLocale() : 'en'); ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo $e($ref); ?> - <?php echo $word('evidence'); ?></title>
<style>
    body { font-family: 'Segoe UI', Tahoma, sans-serif; color: #111; background: #fff; margin: var(--space-6, 24px); font-size: var(--font-size-md, 13px); line-height: 1.5; }
    h1 { font-size: var(--font-size-3xl, 20px); margin: 0 0 var(--space-1, 4px); } h2 { font-size: var(--font-size-xl, 16px); margin: 28px 0 var(--space-2, 8px); border-bottom: 2px solid #333; padding-bottom: var(--space-1, 4px); }
    h3 { font-size: var(--font-size-lg, 14px); margin: var(--space-4, 16px) 0 6px; }
    table { border-collapse: collapse; width: 100%; margin: 6px 0 var(--space-3, 12px); } th, td { border: 1px solid #ccc; padding: 5px 7px; text-align: left; vertical-align: top; }
    th { background: #f3f3f3; width: 22%; }
    .meta { color: #555; } .box { border: 1px solid #ccc; padding: var(--space-2, 8px) 10px; margin: var(--space-1, 4px) 0 var(--space-3, 12px); }
    .baseline { background: #fff8e1; border-color: #e0c06a; }
    .flag { display: inline-block; padding: 0 6px; border: 1px solid #999; border-radius: var(--radius-lg, 8px); font-size: var(--font-size-xs, 11px); margin-left: var(--space-1, 4px); }
    .noprint { margin-bottom: var(--space-4, 16px); } @media print { .noprint { display: none; } h2 { page-break-after: avoid; } .box, tr { page-break-inside: avoid; } }
</style>
</head>
<body>
<div class="noprint"><button onclick="window.print()"><?php echo $word('print'); ?></button></div>
<h1><?php echo $e($ref); ?>: <?php echo $e($c['title']); ?></h1>
<div class="meta"><?php echo $word('exported', ['name' => $meName, 'at' => gmdate('Y-m-d H:i')]); ?></div>

<h2>1. <?php echo $word('change'); ?></h2>
<table>
    <tr><th><?php echo $word('status'); ?></th><td><?php echo $e($c['status_name']); ?> (<?php echo $word('stage', ['stage' => $c['status_stage'] ?? t('change-management.evidence.unclassified')]); ?>)</td></tr>
    <tr><th><?php echo $word('type_priority_impact'); ?></th><td><?php echo $e($c['type_name']); ?> / <?php echo $e($c['priority_name']); ?> / <?php echo $e($c['impact_name']); ?></td></tr>
    <tr><th><?php echo $word('category'); ?></th><td><?php echo $e($c['category_name'] ?? $c['category']); ?></td></tr>
    <tr><th><?php echo $word('requester_assigned_to_approver'); ?></th><td><?php echo $e($c['requester_name']); ?> / <?php echo $e($c['assigned_name']); ?> / <?php echo $e($c['approver_name']); ?></td></tr>
    <tr><th><?php echo $word('cab'); ?></th><td><?php echo $c['cab_required'] ? $word('cab_required', ['type' => $c['cab_approval_type']]) : $word('cab_optional'); ?></td></tr>
    <?php // #246: the ratings in the words of the policy they were given under, and which policy that was.
    $rpVer = isset($c['risk_policy_version_id']) && $c['risk_policy_version_id'] !== null ? (int)$c['risk_policy_version_id'] : null;
    $rpc = ChangeRiskPolicy::content($conn, $rpVer);
    $rpLv = function (string $axis, $n) use ($rpc) { $n = (int)$n; $lv = $rpc[$axis][$n - 1] ?? null; return $n ? ($lv ? $lv['label'] . ' (' . t('change-management.evidence.level', ['n' => $n, 'total' => count($rpc[$axis])]) . ')' : (string)$n) : ''; }; ?>
    <tr><th><?php echo $word('risk'); ?></th><td><?php echo $word('rating', [
    'likelihood' => $rpLv('likelihood', $c['risk_likelihood']), 'impact' => $rpLv('impact', $c['risk_impact_score']),
    'score' => $c['risk_score'], 'level' => $c['risk_level'],
]); ?><br><?php echo $word('policy', ['version' => ChangeRiskPolicy::describeVersion($conn, $rpVer)]); ?></td></tr>
    <tr><th><?php echo $word('work_window'); ?></th><td><?php echo $word('window', ['start' => $c['work_start_datetime'], 'end' => $c['work_end_datetime']]); ?></td></tr>
    <tr><th><?php echo $word('outage_window'); ?></th><td><?php echo $word('window', ['start' => $c['outage_start_datetime'], 'end' => $c['outage_end_datetime']]); ?></td></tr>
    <tr><th><?php echo $word('approved'); ?></th><td><?php echo $utc($c['approval_datetime']); ?></td></tr>
    <tr><th><?php echo $word('created'); ?></th><td><?php echo $utc($c['created_datetime']); ?> <?php echo $word('by'); ?> <?php echo $e($c['created_by_name']); ?>; <?php echo $word('last_modified'); ?> <?php echo $utc($c['modified_datetime']); ?></td></tr>
</table>
<?php foreach (ChangeRevisions::FIELDS as $col => [$format, $label]): ?>
<h3><?php echo $e($fieldLabel($col)); ?></h3>
<div class="box"><?php echo $rich($c[$col] ?? null, $format); ?></div>
<?php endforeach; ?>

<?php // GH #558: the change's checklists - every step's answer, its comment, and who answered when.
require_once __DIR__ . '/../includes/services/checklists.php';
$chkLists = ChecklistsService::changeChecklistsReady($conn) ? ChecklistsService::changeChecklists($conn, $changeId) : [];
$chkWord = ['pass' => t('change-management.evidence.done'), 'fail' => t('change-management.evidence.failed'), 'na' => t('change-management.evidence.na')];
foreach ($chkLists as $cl): ?>
<h3><?php echo $word($cl['failed_items'] ? 'checklist_failed' : 'checklist', [
    'title' => $cl['title'], 'answered' => (int)$cl['answered_items'], 'total' => (int)$cl['total_items'],
    'failed' => (int)$cl['failed_items'],
]); ?></h3>
<table>
    <tr><th style="width:4%">#</th><th style="width:36%"><?php echo $word('step'); ?></th><th style="width:14%"><?php echo $word('answer'); ?></th><th><?php echo $word('comment'); ?></th><th style="width:20%"><?php echo $word('by_when'); ?></th></tr>
    <?php foreach ($cl['items'] as $n => $it): ?>
    <tr><td><?php echo $n + 1; ?></td><td><?php echo $e($it['title']); ?><?php echo (int)$it['is_mandatory'] ? '' : ' <span class="flag">' . $word('optional') . '</span>'; ?></td>
        <td><?php echo $it['result'] ? $e($chkWord[$it['result']] ?? $it['result']) : '<em>' . $word('unanswered') . '</em>'; ?></td>
        <td><?php echo $e($it['exception_note']); ?></td>
        <td><?php echo $it['result'] ? $e($it['answered_by_name']) . '<br>' . $utc($it['answered_datetime']) : ''; ?></td></tr>
    <?php endforeach; ?>
</table>
<?php endforeach; ?>

<h2>2. <?php echo $word('rounds', ['n' => count($rounds)]); ?></h2>
<?php if (!$rounds): ?><p><?php echo $word('no_round'); ?></p><?php endif; ?>
<?php foreach ($rounds as $r): ?>
<h3><?php echo $word('round', ['n' => (int)$r['round_no'], 'route' => $r['route'], 'state' => $r['state']]); ?></h3>
<table>
    <tr><th><?php echo $word('opened'); ?></th><td><?php echo $utc($r['opened_at']); ?><?php echo $r['opened_by_name'] ? ' ' . $word('by') . ' ' . $e($r['opened_by_name']) : ''; ?></td></tr>
    <tr><th><?php echo $word('decided'); ?></th><td><?php echo $r['decided_at'] ? $utc($r['decided_at']) . ($r['decided_by_name'] ? ' ' . $word('by') . ' ' . $e($r['decided_by_name']) : '') : '-'; ?></td></tr>
    <tr><th><?php echo $word('independent'); ?></th><td><?php echo $r['is_independent'] === null ? '-' : ($r['is_independent'] ? $word('yes') : $word('not_independent')); ?></td></tr>
    <?php if ($r['decision_note']): ?><tr><th><?php echo $word('decision_note'); ?></th><td><?php echo $e($r['decision_note']); ?></td></tr><?php endif; ?>
    <?php if ($r['closed_reason']): ?><tr><th><?php echo $word('closed_because'); ?></th><td><?php echo $e($r['closed_reason']); ?></td></tr><?php endif; ?>
    <tr><th><?php echo $word('content_fingerprint'); ?></th><td><code><?php echo $e($r['content_hash'] ?? '-'); ?></code></td></tr>
    <?php if (!empty($r['snapshot']['revisions'])): ?>
    <tr><th><?php echo $word('text_it_was_given'); ?></th><td><?php foreach ($r['snapshot']['revisions'] as $f => $rid): ?><?php echo $e($fieldLabel($f)); ?>: <?php echo $word('revision_ref'); ?><?php echo (int)$rid; ?><br><?php endforeach; ?></td></tr>
    <?php endif; ?>
</table>
<?php if ($r['votes']): ?>
<table>
    <tr><th><?php echo $word('voter'); ?></th><th><?php echo $word('vote'); ?></th><th><?php echo $word('when'); ?></th><th><?php echo $word('counted'); ?></th><th><?php echo $word('version'); ?></th></tr>
    <?php foreach ($r['votes'] as $v): ?>
    <tr><td><?php echo $e($v['analyst_name'] ?? t('change-management.evidence.former')); ?><?php echo $v['is_required'] ? '' : ' (' . $word('optional') . ')'; ?></td>
        <td><?php echo $e($v['vote']); ?><?php echo $v['comment'] ? ': ' . $e($v['comment']) : ''; ?></td>
        <td><?php echo $utc($v['voted_at']); ?></td>
        <td><?php echo $v['is_counted'] ? $word('yes') : $word('not_counted'); ?></td>
        <td><?php echo $v['was_current'] === null ? $word('not_stated') : ($v['was_current'] ? $word('current') : $word('an_earlier_version')); ?></td></tr>
    <?php endforeach; ?>
</table>
<?php endif; ?>
<?php if ($r['route'] === 'pre_authorised' && !empty($r['snapshot']['template_version_id'])):
    $tv = ChangeTemplates::version($conn, (int)$r['snapshot']['template_version_id']); if ($tv): ?>
<div class="box">
<strong><?php echo $word('pre_authorised', ['name' => $tv['template_name'], 'version' => (int)$tv['version_no']]); ?></strong><br>
    <?php echo $word('approved_by'); ?> <?php echo $e($tv['approved_by_name']); ?> <?php echo $word('on'); ?> <?php echo $utc($tv['approved_datetime']); ?><?php echo $tv['approval_note'] ? ': ' . $e($tv['approval_note']) : ''; ?>.
    <?php echo $word('submitted_by'); ?> <?php echo $e($tv['created_by_name']); ?>.<br>
    <strong><?php echo $word('use_it_for'); ?></strong> <?php echo $e($tv['content']['scope_use'] ?? '-'); ?><br>
    <strong><?php echo $word('not_for'); ?></strong> <?php echo $e($tv['content']['scope_not'] ?? '-'); ?><br>
    <strong><?php echo $word('completed_per_change'); ?></strong> <?php echo $e(implode(', ', $tv['content']['open'] ?? [])); ?>
    <?php foreach (($tv['content']['values'] ?? []) as $col => $val): if ($val === null || $val === '') continue; ?>
    <div style="margin-top:6px;"><em><?php echo $e($col); ?></em>: <?php echo is_numeric($val) ? $e($val) : $rich($val); ?></div>
    <?php endforeach; ?>
</div>
<?php endif; endif; ?>
<?php endforeach; ?>

<h2>3. <?php echo $word('history', ['n' => count($revisions)]); ?></h2>
<?php $lastField = null; foreach ($revisions as $rv): if ($rv['field_key'] !== $lastField): $lastField = $rv['field_key']; ?>
<h3><?php echo $e($fieldLabel($rv['field_key'])); ?></h3>
<?php endif; ?>
<div class="box<?php echo $rv['is_baseline'] ? ' baseline' : ''; ?>">
    <div class="meta"><?php echo $word('revision'); ?><?php echo (int)$rv['id']; ?> -
    <?php if ($rv['is_baseline']): ?><?php echo $word('as_found'); ?> <?php echo $utc($rv['created_datetime']); ?>, <?php echo $word('baseline'); ?>
    <?php elseif ($rv['field_key'] === 'comment'): ?><?php echo $word('comment_by'); ?> <?php echo $e($rv['editor_name'] ?? t('change-management.evidence.unknown')); ?>, <?php echo $word('written'); ?> <?php echo $utc($rv['created_datetime']); ?>, <?php echo $word('deleted'); ?>
    <?php else: ?><?php echo $e($rv['editor_name'] ?? ($rv['source'] === 'system' ? t('change-management.evidence.outside') : t('change-management.evidence.unknown_editor'))); ?>, <?php echo $utc($rv['created_datetime']); ?> (<?php echo $e($rv['source']); ?>)<?php endif; ?>
    - sha256 <code><?php echo $e(substr($rv['content_hash'], 0, 16)); ?>…</code></div>
    <?php echo $rich($rv['content'], $rv['content_format']); ?>
</div>
<?php endforeach; ?>

<h2>4. <?php echo $word('audit'); ?></h2>
<table>
    <tr><th><?php echo $word('when'); ?></th><th><?php echo $word('who'); ?></th><th><?php echo $word('what'); ?></th></tr>
    <?php foreach ($audit as $a): ?>
    <tr><td><?php echo $utc($a['created_datetime']); ?></td><td><?php echo $e($a['analyst_name']); ?></td>
        <td><?php echo $e($a['action_type']); ?><?php echo $a['field_name'] ? ' - ' . $e($a['field_name']) : ''; ?>
            <?php echo $a['old_value'] !== null ? ': ' . $e($a['old_value']) : ''; ?><?php echo $a['new_value'] !== null ? ' → ' . $e($a['new_value']) : ''; ?></td></tr>
    <?php endforeach; ?>
</table>
<?php foreach ($comments as $cm): ?>
<div class="box"><div class="meta"><?php echo $e($cm['analyst_name']); ?>, <?php echo $utc($cm['created_datetime']); ?></div><?php echo nl2br($e($cm['comment_text'])); ?></div>
<?php endforeach; ?>

<h2>5. <?php echo $word('attachments', ['n' => count($attachments)]); ?></h2>
<table>
    <tr><th><?php echo $word('file'); ?></th><th><?php echo $word('size'); ?></th><th><?php echo $word('uploaded'); ?></th><th>sha256</th></tr>
    <?php foreach ($attachments as $at): ?>
    <tr><td><?php echo $e($at['file_name']); ?></td><td><?php echo $e($at['file_size']); ?> <?php echo $word('bytes'); ?></td>
        <td><?php echo $utc($at['uploaded_datetime']); ?> <?php echo $word('by'); ?> <?php echo $e($at['uploader']); ?></td>
        <td><code><?php echo $e($at['sha256'] ?? t('change-management.evidence.no_hash')); ?></code></td></tr>
    <?php endforeach; ?>
</table>
</body>
</html>
