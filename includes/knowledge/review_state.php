<?php
/**
 * Knowledge - where an article stands against its review date (GH #478, #481).
 *
 *   'overdue'  the next review date has passed
 *   'soon'     it falls within the next KB_REVIEW_SOON_DAYS days
 *   NULL       no review date, or not due for a while
 *
 * 30 days because Knowledge -> Review calls the same window "upcoming"
 * (api/knowledge/get_review_list.php), so a badge on a card and the Review page
 * never disagree about which articles are coming up.
 *
 * TRAP: decided in SQL against the server's UTC date, never in the browser. A
 * browser in another time zone would mark an article overdue a day early or late
 * compared with the Review page and the reminders (includes/knowledge/review_reminders.php).
 */

const KB_REVIEW_SOON_DAYS = 30;

/** The SQL expression for an article's review state, for the knowledge_articles alias given. */
function knowledgeReviewStateSql(string $alias = 'a'): string
{
    $col = $alias . '.next_review_date';
    return "CASE WHEN $col IS NULL THEN NULL"
         . " WHEN $col < DATE(UTC_TIMESTAMP()) THEN 'overdue'"
         . " WHEN $col <= DATE_ADD(DATE(UTC_TIMESTAMP()), INTERVAL " . KB_REVIEW_SOON_DAYS . " DAY) THEN 'soon'"
         . " ELSE NULL END";
}
