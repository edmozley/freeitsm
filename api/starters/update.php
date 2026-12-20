<?php
/**
 * POST {id, person_name?, person_email?, job_title?, effective_date?, owner_analyst_id?, notes?, move_steps?}
 * - change a case's details after it was opened (GH #588). Only the fields sent change.
 *
 * Who: the case's owner, or somebody who manages Starters & leavers - the same rule as
 * cancelling or reopening (status.php). move_steps (default true) moves every open
 * step's dates with the case's date; StartersService::updateCase() has the rules.
 */
require_once __DIR__ . '/../../includes/starters/api_bootstrap.php';

startersApiRequirePost();
startersApiRun(function () use ($conn, $ctx, $analystId) {
    $in = startersApiBody();
    $id = (int)($in['id'] ?? 0);
    $case = StartersService::loadForActor($conn, $ctx, $id);
    if ((int)$case['owner_analyst_id'] !== $analystId && !analystHasCapability($conn, $analystId, Cap::STARTERS_MANAGE)) {
        startersApiFail('Only the case\'s owner, or somebody who manages Starters & leavers, can change its details.');
    }
    $fields = array_intersect_key($in, array_flip(['person_name', 'person_email', 'job_title', 'effective_date', 'owner_analyst_id', 'notes', 'move_steps']));
    $result = StartersService::updateCase($conn, $ctx, $id, $fields);
    startersApiOk($result);
});
