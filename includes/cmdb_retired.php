<?php
/**
 * Retired CIs (GH #510) - the SQL every reader uses to keep them out.
 *
 * A CI that has left service (a decommissioned server, a cancelled subscription) is
 * retired, not deleted: cmdb_objects.retired_datetime is set and EVERYTHING stays -
 * properties, relationships, ticket links, history. Readers keep it out of the default
 * lists, the pickers, the counts, "If this failed" and data quality's staleness check
 * with cmdbNotRetiredSql(). Retiring and returning to service are
 * CmdbService::retireObject(). Before Database Verification the column is missing:
 * nothing is filtered and nothing fails.
 *
 * @wiki CMDB-History-Developer-Guide
 */

/** Has Database Verification added cmdb_objects.retired_datetime yet? Cached per connection. */
function cmdbRetiredReady(PDO $conn): bool
{
    static $ready = [];
    $k = spl_object_id($conn);
    if (!isset($ready[$k])) {
        try { $conn->query("SELECT retired_datetime FROM cmdb_objects LIMIT 0"); $ready[$k] = true; }
        catch (Throwable $e) { $ready[$k] = false; }
    }
    return $ready[$k];
}

/** ' AND <alias>.retired_datetime IS NULL', or '' before Database Verification. */
function cmdbNotRetiredSql(PDO $conn, string $alias = 'o'): string
{
    return cmdbRetiredReady($conn) ? " AND {$alias}.retired_datetime IS NULL" : '';
}
