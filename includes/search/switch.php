<?php
/**
 * Global Search: its switches, read cheaply.
 *
 * Kept apart from global.php, which pulls in the whole search (search.php,
 * corpus.php, records.php): Ctrl-K asks "is Global Search on for this analyst?"
 * on every analyst page, and only these few reads are needed for that.
 */

/** system_settings key of the on/off switch. Unset means off (upgrades change nothing). */
const GLOBAL_SEARCH_SETTING = 'global_search_enabled';
/** system_settings key of "Show a search box on the home page" (D7). Unset means off. */
const GLOBAL_SEARCH_HOME_BOX_SETTING = 'global_search_home_box';
/**
 * One system_settings value, or null when it is unset or cannot be read. Every
 * Global Search setting reads "unset = off", so a read that fails is off too:
 * the feature stays hidden rather than appearing half-configured.
 *
 * @param string $key  the setting_key
 */
function globalSearchSettingGet(PDO $conn, string $key): ?string
{
    try {
        $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
        $st->execute([$key]);
        $v = $st->fetchColumn();
        return $v === false ? null : (string)$v;
    } catch (Throwable) {
        return null;
    }
}

/** Is Global Search switched on for this install? Off unless an administrator turned it on. */
function globalSearchEnabled(PDO $conn): bool
{
    return globalSearchSettingGet($conn, GLOBAL_SEARCH_SETTING) === '1';
}

/**
 * Does the home page show the search box (D7)? Only while Global Search is on,
 * and only once an administrator has ticked it: the tick does nothing while the
 * search is off, so switching the search off hides the box without forgetting it.
 */
function globalSearchHomeBox(PDO $conn): bool
{
    return globalSearchEnabled($conn) && globalSearchSettingGet($conn, GLOBAL_SEARCH_HOME_BOX_SETTING) === '1';
}

/**
 * May this analyst use Global Search here and now: switched on, and at least one
 * module it covers (a cheap check on the grants, for every page's Ctrl-K, the
 * home page and the results page - the search itself judges every row again).
 */
function globalSearchAvailableFor(PDO $conn, int $analystId): bool
{
    if (!globalSearchEnabled($conn)) return false;
    $grants = modulesWithoutSwitchedOff($conn, getAnalystAllowedModules($conn, $analystId));
    return $grants === null || (bool)array_intersect(array_keys(searchApiModuleResources()), $grants);
}

/**
 * The v1 resource each searchable module needs `read` on, for an API key.
 * Documents need the documents resource; internal notes need ticket_notes.
 */
function searchApiModuleResources(): array
{
    return ['tickets' => 'tickets', 'tasks' => 'tasks', 'changes' => 'changes', 'problems' => 'problems',
            'contracts' => 'contracts', 'projects' => 'projects', 'knowledge' => 'knowledge'];
}
