<?php
/**
 * Who may open a System page - the one rule, used by page_gate.php and header.php (GH #263).
 */
require_once __DIR__ . '/../../includes/functions.php';

/**
 * May this analyst open this System page?
 *
 * An administrator may open any; every analyst may open Preferences, their own.
 * A page that moved here from a module keeps the people who could use it there
 * (GH #263): it sets $system_page_grant = ['module' => 'assets', 'cap' => capKey(Cap::ASSETS_INTUNE)]
 * before requiring this file, and an analyst with that module and capability may
 * open it too. Its endpoints check the same capability, as they always did.
 *
 * @param ?array $grant  ['module' => string, 'cap' => capability key string], ['trust_center' => true]
 *   (the Trust Center's own setting decides), or null - the page's own exception.
 *   TRAP: the key, not the Cap enum - an enum held in an array is what tests/cap-enum-usage.php
 *   forbids (compared with a string it is silently false); Cap::from() turns it back below.
 */
function systemPageAllowed(PDO $conn, int $analystId, string $page, ?array $grant): bool
{
    if ($page === 'preferences') return true;
    if (analystIsAdmin($conn, $analystId)) return true;
    // The Trust Center (roadmap item 5): opened by whoever its own setting allows -
    // administrators only by default, or named people, or every analyst.
    if (!empty($grant['trust_center'])) {
        require_once __DIR__ . '/../../includes/trust_center.php';
        return trustCenterAllowed($conn, $analystId);
    }
    if ($grant === null || empty($grant['module']) || !isset($grant['cap'])) return false;
    require_once __DIR__ . '/../../includes/rbac.php';
    try {
        return analystCanAccessModule($conn, $analystId, (string)$grant['module'])
            && analystHasCapability($conn, $analystId, Cap::from((string)$grant['cap']));
    } catch (Throwable $e) {
        return false;   // fail closed
    }
}
