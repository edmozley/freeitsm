<?php
/**
 * Inventory agent keys (the `apikeys` table, Software -> Settings -> API keys) are stored as a
 * SHA-256 hash (`apikey_hash`) with only their first 8 characters kept in `apikey`, so the list
 * can tell keys apart. The full key is shown once, when it is made. Database Verification hashes
 * existing keys once (api/system/db_verify.php); they keep working.
 *
 * Every lookup goes through agentKeyWhere() / agentKeyParams():
 *
 *   $st = $conn->prepare('SELECT id FROM apikeys WHERE ' . agentKeyWhere($conn) . ' AND active = 1');
 *   $st->execute(agentKeyParams($conn, $key));
 *
 * TRAP: before Database Verification has added `apikey_hash` the old plain-text compare is used,
 *   so agents keep reporting through an upgrade - never assume the column is there.
 *
 * @wiki Security-Overview
 */

/** Is the hash column there yet? Asked once per request. */
function agentKeyHashReady(PDO $conn): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    try { $conn->query('SELECT apikey_hash FROM apikeys LIMIT 0'); return $ready = true; }
    catch (Throwable $e) { return $ready = false; }
}

/**
 * Database Verification, once: every key not yet hashed gets its SHA-256 (MariaDB's SHA2() gives
 * the same lowercase hex as PHP's hash('sha256')) and keeps only its first 8 characters. Keys of
 * 8 characters or fewer are left alone. Safe to run again. Returns how many were hashed.
 */
function agentKeysHashExisting(PDO $conn): int
{
    return (int)$conn->exec("UPDATE apikeys SET apikey_hash = SHA2(apikey, 256), apikey = LEFT(apikey, 8)
                              WHERE apikey_hash IS NULL AND apikey IS NOT NULL AND CHAR_LENGTH(apikey) > 8");
}

/**
 * The WHERE condition that finds a key: its hash, or - for a row not yet hashed (made before
 * Database Verification ran, or put in by a script) - the plain key. Bind agentKeyParams().
 * TRAP: the plain branch needs `apikey_hash IS NULL` - never match a hashed row's 8-character
 * prefix as if it were a key.
 */
function agentKeyWhere(PDO $conn): string
{
    return agentKeyHashReady($conn) ? '(apikey_hash = ? OR (apikey_hash IS NULL AND apikey = ?))' : 'apikey = ?';
}

/** The values to bind for agentKeyWhere(). */
function agentKeyParams(PDO $conn, string $key): array
{
    return agentKeyHashReady($conn) ? [hash('sha256', $key), $key] : [$key];
}
