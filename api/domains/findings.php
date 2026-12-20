<?php
/**
 * POST - accept a security finding on a domain, or withdraw an acceptance (GH #551).
 *   {action:'accept', domain_id, key, match, reason, review_date?}
 *   {action:'withdraw', id}
 * Thin adapter over DomainsService::acceptFinding() / withdrawAcceptance(). Who may:
 * Domains -> Settings -> Monitoring -> "Who may accept a finding" (the service checks).
 * Out of the analyst's companies reads as not found.
 */
require_once __DIR__ . '/../../includes/domains/api_bootstrap.php';

domainApiRun(function () use ($conn, $ctx) {
    csrfRequireWriteMethod();
    $in = domainApiBody();
    if (($in['action'] ?? '') === 'withdraw') {
        DomainsService::withdrawAcceptance($conn, $ctx, (int)($in['id'] ?? 0));
        domainApiOk();
    }
    $id = DomainsService::acceptFinding($conn, $ctx, $in);
    domainApiOk(['id' => $id]);
});
