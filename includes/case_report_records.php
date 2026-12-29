<?php
/**
 * The optional records in a ticket case report. CaseReport checks the module and
 * company before calling these readers. Do not call the change evidence page:
 * that is a separate export which would log a print even on a preview.
 *
 * @wiki Case-Report-Developer-Guide
 */
final class CaseReportRecords
{
    /** Every row, including long journals. The interactive lists' page limits do not apply on paper. */
    private static function rows(PDO $conn, string $sql, int $id): array
    {
        $st = $conn->prepare($sql);
        $st->execute([$id]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** The problem fields are plain text. The analyst journal has no public-note flag. */
    public static function problem(PDO $conn, int $id, array $opt, array $changeRefs): array
    {
        require_once __DIR__ . '/services/problems.php';
        $rows = self::rows($conn,
            "SELECT p.*, s.name AS status_name, pr.name AS priority_name,
                    a.full_name AS assigned_name, cb.full_name AS created_by_name
               FROM problems p
          LEFT JOIN problem_statuses s ON s.id = p.status_id
          LEFT JOIN problem_priorities pr ON pr.id = p.priority_id
          LEFT JOIN analysts a ON a.id = p.assigned_analyst_id
          LEFT JOIN analysts cb ON cb.id = p.created_by_id WHERE p.id = ?", $id);
        if (!$rows) throw new RuntimeException('Linked problem disappeared');
        $p = $rows[0];
        $p['ref'] = $p['problem_number'] ?: ProblemsService::reference($id);
        $p['changes'] = [];
        if ($changeRefs) {
            $links = self::rows($conn,
                "SELECT change_id FROM change_relations WHERE related_type = 'problem' AND related_id = ?", $id);
            $p['changes'] = array_intersect_key($changeRefs, array_flip(array_column($links, 'change_id')));
        }
        $p['comments'] = $opt['internal'] ? self::rows($conn,
            "SELECT n.note AS body, n.created_datetime, a.full_name AS author, 1 AS is_internal
               FROM problem_notes n LEFT JOIN analysts a ON a.id = n.analyst_id
              WHERE n.problem_id = ? ORDER BY n.created_datetime, n.id", $id) : [];
        $p['history'] = self::history($conn, 'problem', $id, $opt);
        return $p;
    }

    /** Keep rich text, the original risk scale and each approval decision, including earlier rounds. */
    public static function change(PDO $conn, int $id, int $viewer, array $opt): array
    {
        require_once __DIR__ . '/services/changes.php';
        $rows = self::rows($conn,
            "SELECT c.*, ct.name AS type_name, cs.name AS status_name,
                    cp.name AS priority_name, ci.name AS impact_name, cc.name AS category_name,
                    rq.full_name AS requester_name, a.full_name AS assigned_name,
                    ap.full_name AS approver_name, cb.full_name AS created_by_name
               FROM changes c
          LEFT JOIN change_types ct ON ct.id = c.change_type_id
          LEFT JOIN change_statuses cs ON cs.id = c.status_id
          LEFT JOIN change_priorities cp ON cp.id = c.priority_id
          LEFT JOIN change_impacts ci ON ci.id = c.impact_id
          LEFT JOIN change_categories cc ON cc.id = c.category_id
          LEFT JOIN analysts rq ON rq.id = c.requester_id
          LEFT JOIN analysts a ON a.id = c.assigned_to_id
          LEFT JOIN analysts ap ON ap.id = c.approver_id
          LEFT JOIN analysts cb ON cb.id = c.created_by_id WHERE c.id = ?", $id);
        if (!$rows) throw new RuntimeException('Linked change disappeared');
        $c = $rows[0];
        $c['ref'] = ChangesService::reference($id);
        $c['policy'] = ChangeRiskPolicy::describeVersion($conn, $c['risk_policy_version_id']);
        $scale = ChangeRiskPolicy::content($conn, $c['risk_policy_version_id']);
        foreach (['likelihood' => 'risk_likelihood', 'impact' => 'risk_impact_score'] as $axis => $column) {
            $rating = $c[$column];
            $label = $scale[$axis][(int)$rating - 1]['label'] ?? null;
            $c[$axis . '_rating'] = $label ? $label . ' (' . $rating . '/' . count($scale[$axis]) . ')' : ($rating ?? '-');
        }
        $c['rounds'] = changeApprovalRounds($conn, $id);
        $c['cab'] = self::rows($conn,
            "SELECT a.full_name AS name, m.is_required, m.vote, m.vote_comment, m.vote_datetime
               FROM change_cab_members m LEFT JOIN analysts a ON a.id = m.analyst_id
              WHERE m.change_id = ? ORDER BY m.id", $id);
        $c['checklists'] = ChecklistsService::changeChecklistsReady($conn)
            ? ChecklistsService::changeChecklists($conn, $id) : null;
        $c['cis'] = [];
        $c['hidden_cis'] = 0;
        $cmdb = analystCanAccessModule($conn, $viewer, 'cmdb');
        foreach (self::rows($conn,
            "SELECT o.id, o.name FROM change_cmdb_objects l JOIN cmdb_objects o ON o.id = l.cmdb_object_id
              WHERE l.change_id = ? ORDER BY o.name, o.id", $id) as $ci) {
            if ($cmdb && analystCanAccessCmdbObject($conn, $viewer, $ci['id'])) {
                $c['cis'][] = $ci['name'];
            } else {
                $c['hidden_cis']++;
            }
        }
        $c['comments'] = self::rows($conn,
            "SELECT cm.comment_text AS body, cm.is_internal, cm.created_datetime, a.full_name AS author
               FROM change_comments cm LEFT JOIN analysts a ON a.id = cm.analyst_id
              WHERE cm.change_id = ?" . ($opt['internal'] ? '' : ' AND cm.is_internal = 0') . "
           ORDER BY cm.created_datetime, cm.id", $id);
        $c['history'] = self::history($conn, 'change', $id, $opt);
        // TRAP: a deleted comment survives as a text revision without its original visibility.
        $c['revisions'] = in_array('history', $opt['sections'], true) ? self::rows($conn,
            "SELECT r.*, a.full_name AS editor FROM change_text_revisions r
          LEFT JOIN analysts a ON a.id = r.editor_id
              WHERE r.change_id = ?" . ($opt['internal'] ? '' : " AND r.field_key <> 'comment'") . "
           ORDER BY r.created_datetime, r.id", $id) : [];
        $c['attachments'] = in_array('evidence', $opt['sections'], true) ? self::rows($conn,
            "SELECT f.file_name, f.file_size, f.file_type, f.sha256, f.uploaded_datetime, a.full_name AS uploader
               FROM change_attachments f LEFT JOIN analysts a ON a.id = f.uploaded_by_id
              WHERE f.change_id = ? ORDER BY f.uploaded_datetime, f.id", $id) : [];
        return $c;
    }

    /**
     * TRAP: the audit stores comment previews, file names and links as free text,
     * sometimes long after the target was unlinked. Keep the event but never use
     * those strings to name another record whose access cannot be checked today.
     */
    private static function history(PDO $conn, string $type, int $id, array $opt): array
    {
        if (!in_array('history', $opt['sections'], true)) return [];
        $rows = self::rows($conn,
            "SELECT h.action_type, h.field_name, h.old_value, h.new_value, h.created_datetime, a.full_name AS author
               FROM {$type}_audit h LEFT JOIN analysts a ON a.id = h.analyst_id
              WHERE h.{$type}_id = ? ORDER BY h.created_datetime, h.id", $id);
        foreach ($rows as &$h) {
            $field = strtolower((string)$h['field_name']);
            $action = $h['action_type'];
            if (in_array($field, ['linked incident', 'linked_incident', 'linked_change', 'configuration item', 'service status', 'company'], true)
                || (!$opt['internal'] && in_array($action, ['comment', 'comment_deleted'], true))
                || ($action === 'attachment' && !in_array('evidence', $opt['sections'], true))) {
                $h['old_value'] = null;
                $h['new_value'] = null;
                $h['withheld'] = true;
            }
        }
        return $rows;
    }
}
