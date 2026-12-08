<?php
/**
 * Workflow runs, read for the AI tools (MCP expansion Wave 3 - workflow_failures).
 *
 * The company rule is workflowExecutionFilter()'s (includes/workflow_tenancy.php): a run
 * belongs to the company its EVENT belonged to, and stores that event's payload, so a reader
 * sees a run only in their own companies - and a run with no company (a settings event, or one
 * from before the column) only when they can see EVERY company. Here the reader is
 * ['analyst_id', 'company_scope'] and the list is readerCompanyScope()'s - the analyst's
 * companies narrowed by a key's, never widened.
 *
 * Only the run's name, trigger, time and error message are read - never trigger_payload or
 * step_log, which hold the record itself.
 *
 * @wiki Workflow-Engine-Developer-Guide
 */
require_once __DIR__ . '/../tenancy.php';
require_once __DIR__ . '/../workflow_tenancy.php';

class WorkflowRunsService
{
    /**
     * Failed and aborted runs (not dry runs) in the last $days days, grouped by workflow, the
     * one failing most first.
     *
     * @param int $days  1-30
     * @return array rows: workflow, trigger_event, failed, aborted, last_at (UTC), last_error,
     *               workflow_id (null once the workflow was deleted), is_active (null when deleted)
     */
    public static function failuresFor(PDO $conn, array $reader, int $days = 1): array
    {
        $days = max(1, min(30, $days));
        $sql = ''; $args = [];
        if (workflowTenancyActive($conn)) {
            $scope = readerCompanyScope($conn, (int)$reader['analyst_id'], $reader['company_scope'] ?? null);
            if ($scope !== null) {
                // TRAP: IN the companies only - a NULL run is not "the Default company's" here; it
                // is readable only by someone who sees every company (workflowExecutionFilter()).
                $sql = $scope ? ' AND e.tenant_id IN (' . implode(',', array_fill(0, count($scope), '?')) . ')' : ' AND 1 = 0';
                $args = $scope;
            }
        }
        $st = $conn->prepare("SELECT COALESCE(w.name, e.workflow_name, '(deleted workflow)') AS workflow, e.workflow_id, w.is_active,
                                     MAX(e.trigger_event) AS trigger_event,
                                     SUM(e.status = 'failed') AS failed, SUM(e.status = 'aborted') AS aborted,
                                     MAX(e.started_datetime) AS last_at,
                                     SUBSTRING_INDEX(GROUP_CONCAT(COALESCE(e.error_message, '') ORDER BY e.id DESC SEPARATOR '||'), '||', 1) AS last_error
                                FROM workflow_executions e LEFT JOIN workflows w ON w.id = e.workflow_id
                               WHERE e.status IN ('failed', 'aborted') AND e.is_dry_run = 0
                                 AND e.started_datetime >= UTC_TIMESTAMP() - INTERVAL ? DAY$sql
                            GROUP BY workflow, e.workflow_id, w.is_active
                            ORDER BY (SUM(e.status = 'failed') + SUM(e.status = 'aborted')) DESC, last_at DESC LIMIT 20");
        $st->execute(array_merge([$days], $args));
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['failed'] = (int)$r['failed']; $r['aborted'] = (int)$r['aborted'];
            $r['workflow_id'] = $r['workflow_id'] !== null ? (int)$r['workflow_id'] : null;
            $r['is_active'] = $r['is_active'] !== null ? (bool)$r['is_active'] : null;
        }
        return $rows;
    }
}
