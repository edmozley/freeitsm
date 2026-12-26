<?php
/**
 * Worked reporting queries over the reporting views (includes/reporting_views.php) -
 * the questions people actually ask, answered in SQL anyone can copy into Excel,
 * Power BI or a SQL tool. Wiki: Reporting-Queries (written by
 * scripts/gen_reporting_docs.php, with real sample results from a test install).
 *
 * Every query reads ONLY the reporting_* views, never a table: those are the columns
 * FreeITSM promises to keep. tests/reporting-views.php runs every one against the
 * views, so a query here cannot quietly stop working.
 *
 * Plain MySQL 8 / MariaDB 10.5 SQL - no window functions or CTEs a BI tool's query
 * editor might refuse. Times are UTC in the views; the notes say so where it matters.
 * Add new ones at the end of their module's list.
 *
 * @return array<string, array<int, array{title: string, question: string, sql: string, note: string}>>
 */
function reportingQueries(): array
{
    return [
        'Tickets' => [
            [
                'title'    => 'Tickets opened per month',
                'question' => 'How many tickets did we get each month over the last year?',
                'sql'      => "SELECT DATE_FORMAT(created_utc, '%Y-%m') AS month, COUNT(*) AS tickets
FROM reporting_tickets
WHERE created_utc >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)
  AND is_demo = 0
  AND merged_into_ticket_id IS NULL
GROUP BY month
ORDER BY month",
                'note'     => 'Merged tickets are left out so each request counts once. Months are UTC months: a ticket at 00:30 on the 1st in Paris counts in the month before.',
            ],
            [
                'title'    => 'Open tickets by status',
                'question' => 'What is open right now, and where is it?',
                'sql'      => "SELECT status, COUNT(*) AS tickets
FROM reporting_tickets
WHERE status_is_closed = 0 AND is_demo = 0
  AND merged_into_ticket_id IS NULL
GROUP BY status
ORDER BY tickets DESC",
                'note'     => 'Open means status_is_closed = 0, not a status name: a "Resolved" status is often not a closed one, so it belongs here. Merged-away tickets are left out so each request counts once.',
            ],
            [
                'title'    => 'Average time to close, by priority',
                'question' => 'How long do tickets take to close, by priority, over the last 90 days?',
                'sql'      => "SELECT priority, COUNT(*) AS closed_tickets,
       ROUND(AVG(minutes_to_close) / 60, 1) AS avg_hours_to_close
FROM reporting_tickets
WHERE closed_utc >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)
  AND is_demo = 0 AND merged_into_ticket_id IS NULL
GROUP BY priority
ORDER BY avg_hours_to_close",
                'note'     => 'Clock hours, nights and weekends included, and SLA pauses not taken off. For SLA targets met, use the SLA compliance block in Report Packs, which uses your business calendars.',
            ],
            [
                'title'    => 'Age of the open backlog',
                'question' => 'How old are the tickets still open?',
                'sql'      => "SELECT CASE
         WHEN created_utc >= DATE_SUB(NOW(), INTERVAL 1 DAY)  THEN '1. under a day'
         WHEN created_utc >= DATE_SUB(NOW(), INTERVAL 7 DAY)  THEN '2. 1 to 7 days'
         WHEN created_utc >= DATE_SUB(NOW(), INTERVAL 30 DAY) THEN '3. 8 to 30 days'
         ELSE '4. over 30 days' END AS age,
       COUNT(*) AS tickets
FROM reporting_tickets
WHERE status_is_closed = 0 AND is_demo = 0
  AND merged_into_ticket_id IS NULL
GROUP BY age
ORDER BY age",
                'note'     => 'The numbers in front keep the bands in order when a tool sorts them as text. Merged-away tickets are left out so each request counts once.',
            ],
            [
                'title'    => 'Busiest categories',
                'question' => 'What are people asking about most, over the last 90 days?',
                'sql'      => "SELECT COALESCE(category, '(no category)') AS category, COUNT(*) AS tickets
FROM reporting_tickets
WHERE created_utc >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)
  AND is_demo = 0 AND merged_into_ticket_id IS NULL
GROUP BY category
ORDER BY tickets DESC
LIMIT 10",
                'note'     => 'Tickets with no category are shown as such rather than dropped, so the gap is visible.',
            ],
            [
                'title'    => 'Tickets per company per month',
                'question' => 'For a service provider: how many tickets did each customer raise each month?',
                'sql'      => "SELECT company_name, DATE_FORMAT(created_utc, '%Y-%m') AS month, COUNT(*) AS tickets
FROM reporting_tickets
WHERE created_utc >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)
  AND is_demo = 0 AND merged_into_ticket_id IS NULL
GROUP BY company_name, month
ORDER BY company_name, month",
                'note'     => 'company_id and company_name are never empty: tickets with no company belong to the Default company.',
            ],
            [
                'title'    => 'First-time fix rate by team',
                'question' => 'Of the tickets closed this quarter, how many were fixed first time?',
                'sql'      => "SELECT COALESCE(team, '(no team)') AS team,
       SUM(first_time_fix = 1) AS fixed_first_time,
       SUM(first_time_fix IS NOT NULL) AS answered,
       ROUND(100 * SUM(first_time_fix = 1) / NULLIF(SUM(first_time_fix IS NOT NULL), 0)) AS percent
FROM reporting_tickets
WHERE closed_utc >= DATE_SUB(CURDATE(), INTERVAL 3 MONTH) AND is_demo = 0
  AND merged_into_ticket_id IS NULL
GROUP BY team
ORDER BY percent DESC",
                'note'     => 'Only tickets where someone answered the first-time-fix question count towards the percentage; blank answers are not counted as failures. Merged-away tickets are left out so each request counts once.',
            ],
            [
                'title'    => 'Workload by owner',
                'question' => 'Who owns how many open tickets?',
                'sql'      => "SELECT COALESCE(owner_name, '(nobody)') AS owner, COUNT(*) AS open_tickets
FROM reporting_tickets
WHERE status_is_closed = 0 AND is_demo = 0
  AND merged_into_ticket_id IS NULL
GROUP BY owner
ORDER BY open_tickets DESC",
                'note'     => 'owner_id is the person shown as Owner on the ticket. The tickets table also has an older assigned-analyst column that can be out of date - the view does not use it. Merged-away tickets are left out so each request counts once.',
            ],
        ],
        'Changes' => [
            [
                'title'    => 'Changes by type and status',
                'question' => 'What changes were raised in the last 90 days, by type, and where are they now?',
                'sql'      => "SELECT change_type, status, COUNT(*) AS changes
FROM reporting_changes
WHERE created_utc >= DATE_SUB(CURDATE(), INTERVAL 90 DAY) AND is_demo = 0
GROUP BY change_type, status
ORDER BY change_type, changes DESC",
                'note'     => '',
            ],
            [
                'title'    => 'Change success rate',
                'question' => 'Of the changes reviewed after they were done, how many were successful?',
                'sql'      => "SELECT change_type,
       SUM(pir_was_successful = 1) AS successful,
       SUM(pir_was_successful = 0) AS unsuccessful,
       ROUND(100 * SUM(pir_was_successful = 1) / NULLIF(COUNT(pir_was_successful), 0)) AS percent_successful
FROM reporting_changes
WHERE is_demo = 0
GROUP BY change_type",
                'note'     => 'Only changes with a post-implementation review count; one not yet reviewed is neither a success nor a failure.',
            ],
            [
                'title'    => 'Changes coming up',
                'question' => 'What work is planned in the next 14 days?',
                'sql'      => "SELECT change_ref, title, change_type, status, risk_level, assigned_to_name, work_start_utc, work_end_utc
FROM reporting_changes
WHERE work_start_utc BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL 14 DAY)
  AND status_is_closed = 0 AND is_demo = 0
ORDER BY work_start_utc",
                'note'     => 'Times are UTC: convert them before printing a schedule for people in another time zone.',
            ],
        ],
        'Problems' => [
            [
                'title'    => 'Open problems with the most tickets',
                'question' => 'Which open problems are causing the most tickets?',
                'sql'      => "SELECT problem_number, title, priority, status, is_known_error, linked_ticket_count
FROM reporting_problems
WHERE status_is_closed = 0 AND is_demo = 0
ORDER BY linked_ticket_count DESC, priority
LIMIT 20",
                'note'     => '',
            ],
            [
                'title'    => 'Known errors',
                'question' => 'How many problems are known errors (cause or workaround known), and how many are still being investigated?',
                'sql'      => "SELECT CASE WHEN is_known_error = 1 THEN 'Known error' ELSE 'Under investigation' END AS state,
       COUNT(*) AS open_problems
FROM reporting_problems
WHERE status_is_closed = 0 AND is_demo = 0
GROUP BY state",
                'note'     => '',
            ],
        ],
        'Assets' => [
            [
                'title'    => 'Assets by type and status',
                'question' => 'What do we have, and in what state?',
                'sql'      => "SELECT COALESCE(asset_type, '(no type)') AS asset_type, COALESCE(status, '(no status)') AS status, COUNT(*) AS assets
FROM reporting_assets
WHERE is_demo = 0
GROUP BY asset_type, status
ORDER BY asset_type, assets DESC",
                'note'     => '',
            ],
            [
                'title'    => 'Warranties ending soon',
                'question' => 'Which assets in use come out of warranty in the next 90 days?',
                'sql'      => "SELECT asset_tag, hostname, asset_type, model, location, warranty_expiry
FROM reporting_assets
WHERE warranty_expiry BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 90 DAY)
  AND status_is_retired = 0 AND is_demo = 0
ORDER BY warranty_expiry",
                'note'     => '',
            ],
            [
                'title'    => 'Not seen by inventory for 30 days',
                'question' => 'Which assets in use have stopped reporting in?',
                'sql'      => "SELECT asset_tag, hostname, asset_type, location, last_seen_utc
FROM reporting_assets
WHERE last_seen_utc < DATE_SUB(NOW(), INTERVAL 30 DAY)
  AND status_is_retired = 0 AND is_demo = 0
ORDER BY last_seen_utc",
                'note'     => 'Only assets that inventory has seen at least once: one never scanned has no last_seen_utc and is not in this list.',
            ],
            [
                'title'    => 'Spend by year and cost centre',
                'question' => 'What did we spend on assets each year, by cost centre?',
                'sql'      => "SELECT YEAR(purchase_date) AS year,
       COALESCE(CONCAT(cost_centre_code, ' ', cost_centre_name), '(no cost centre)') AS cost_centre,
       COUNT(*) AS assets, SUM(purchase_cost) AS spend
FROM reporting_assets
WHERE purchase_date IS NOT NULL AND is_demo = 0
GROUP BY year, cost_centre
ORDER BY year DESC, spend DESC",
                'note'     => 'purchase_cost is as recorded on each asset, in your own currency; assets with no cost add nothing to the total but are counted.',
            ],
        ],
    ];
}
