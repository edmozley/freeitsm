<?php
/**
 * The browser extension's keys (wiki Browser-Extension-Design).
 *
 * The Watchtower browser extension used to authenticate with a key from Software ->
 * Settings -> API keys - the same table (`apikeys`) as the inventory agents, whose keys
 * are run on every PC. So any of those keys opened the Watchtower summary as the analyst
 * who made it. Now:
 *
 *   - PERSONAL KEYS (`extension_keys`, prefix fext_): made by an analyst for themselves -
 *     Connect from the extension, or Preferences - and reading only their own Watchtower
 *     summary. Only the SHA-256 is stored. Who may make one is System -> Browser extension:
 *     anyone with Watchtower, only analysts an administrator ticks (the default - an
 *     administrator used to hand keys out), or nobody.
 *   - OLD SOFTWARE KEYS still open the summary for a grace period (30 days from the first
 *     time it is asked), unless an inventory agent has used the key: the agents' endpoints
 *     stamp `agent_used_datetime`, and from then on that key never opens the summary.
 *     Inventory itself is untouched - the agents accept every Software key as before.
 *
 * Every check runs on every request: a deactivated analyst, one without Watchtower, one no
 * longer allowed, a revoked key - each stops at the next poll.
 */
require_once __DIR__ . '/agent_keys.php';   // agentKeyWhere() - Software keys are stored hashed

const EXT_KEY_PREFIX = 'fext_';
const EXT_POLICY_SETTING = 'extension_connect_policy';
const EXT_LEGACY_UNTIL_SETTING = 'extension_legacy_keys_until';
const EXT_LEGACY_GRACE_DAYS = 30;
/** Who may connect: anyone with Watchtower, only those an administrator ticks, nobody. */
const EXT_POLICIES = ['anyone', 'allowed', 'nobody'];

/** The table and column exist (Database Verification has run since the upgrade). */
function extKeysReady(PDO $conn): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $conn->query('SELECT rate_window, rate_count FROM extension_keys LIMIT 0');
        $conn->query('SELECT extension_access FROM analysts LIMIT 0');
        $conn->query('SELECT agent_used_datetime, extension_used_datetime FROM apikeys LIMIT 0');
        return $ready = true;
    } catch (Throwable) {
        return $ready = false;
    }
}

/** One system_settings value, or null. */
function extSetting(PDO $conn, string $key): ?string
{
    try {
        $st = $conn->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?');
        $st->execute([$key]);
        $v = $st->fetchColumn();
        return $v === false ? null : (string)$v;
    } catch (Throwable) {
        return null;
    }
}

function extSetSetting(PDO $conn, string $key, string $value): void
{
    $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
         ->execute([$key, $value]);
}

/** Who may connect. Default 'allowed': before this, an administrator handed the keys out. */
function extPolicy(PDO $conn): string
{
    $p = extSetting($conn, EXT_POLICY_SETTING);
    return in_array($p, EXT_POLICIES, true) ? $p : 'allowed';
}

/**
 * The last day an old Software key may open the summary (Y-m-d, UTC). Set the first time
 * it is asked for - the first request after the upgrade - so every install gets the full
 * grace period whenever it upgrades.
 */
function extLegacyDeadline(PDO $conn): string
{
    $v = extSetting($conn, EXT_LEGACY_UNTIL_SETTING);
    if ($v !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) return $v;
    $v = gmdate('Y-m-d', strtotime('+' . EXT_LEGACY_GRACE_DAYS . ' days'));
    try { extSetSetting($conn, EXT_LEGACY_UNTIL_SETTING, $v); } catch (Throwable) {}
    return $v;
}

/**
 * May this analyst connect a browser (and may their keys keep working)? Active, with
 * Watchtower, and the policy lets them.
 */
function extMayConnect(PDO $conn, int $analystId): bool
{
    if ($analystId <= 0 || !extKeysReady($conn)) return false;
    $policy = extPolicy($conn);
    if ($policy === 'nobody') return false;
    $st = $conn->prepare('SELECT is_active, extension_access FROM analysts WHERE id = ?');
    $st->execute([$analystId]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    if (!$a || !(int)$a['is_active']) return false;
    if ($policy === 'allowed' && !(int)$a['extension_access']) return false;
    return analystCanAccessModule($conn, $analystId, 'watchtower');
}

/**
 * Make a personal key. Returns the key - shown or handed to the extension once, never
 * stored (only its hash). Logged to system_logs ('extension_connected').
 *
 * @param string $label  what it is for, e.g. "Chrome on LAPTOP-7" - shown in the lists
 * @throws RuntimeException  when the analyst may not connect
 */
function extCreateKey(PDO $conn, int $analystId, string $label): string
{
    if (!extMayConnect($conn, $analystId)) throw new RuntimeException('not_allowed');
    $key = EXT_KEY_PREFIX . bin2hex(random_bytes(24));
    $label = mb_substr(trim($label), 0, 100) ?: 'Browser extension';
    $conn->prepare('INSERT INTO extension_keys (analyst_id, key_hash, key_hint, label, created_datetime) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())')
         ->execute([$analystId, hash('sha256', $key), substr($key, -4), $label]);
    $id = (int)$conn->lastInsertId();
    extLog($conn, 'extension_connected', $analystId, ['key_id' => $id, 'label' => $label]);
    return $key;
}

/**
 * Revoke a key. An analyst may revoke their own; pass $ownerId = null for an administrator.
 * Returns whether a key was revoked.
 */
function extRevokeKey(PDO $conn, int $keyId, ?int $ownerId, int $byAnalystId): bool
{
    $sql = 'UPDATE extension_keys SET active = 0 WHERE id = ? AND active = 1' . ($ownerId !== null ? ' AND analyst_id = ?' : '');
    $st = $conn->prepare($sql);
    $st->execute($ownerId !== null ? [$keyId, $ownerId] : [$keyId]);
    if (!$st->rowCount()) return false;
    extLog($conn, 'extension_revoked', $byAnalystId, ['key_id' => $keyId]);
    return true;
}

/** The active keys - one analyst's, or (null) everyone's for the administrator's list. */
function extKeysList(PDO $conn, ?int $analystId = null): array
{
    if (!extKeysReady($conn)) return [];
    $st = $conn->prepare('SELECT k.id, k.analyst_id, a.full_name AS analyst_name, k.key_hint, k.label, k.created_datetime, k.last_used_datetime
                            FROM extension_keys k LEFT JOIN analysts a ON a.id = k.analyst_id
                           WHERE k.active = 1' . ($analystId !== null ? ' AND k.analyst_id = ?' : '') . '
                        ORDER BY a.full_name, k.created_datetime DESC');
    $st->execute($analystId !== null ? [$analystId] : []);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Old Software keys still opening the summary: used by the extension in the last 30 days
 * and never by an agent - for the administrator's banner. [count, last_used].
 */
function extLegacyInUse(PDO $conn): array
{
    if (!extKeysReady($conn)) return [0, null];
    $r = $conn->query("SELECT COUNT(*) AS n, MAX(extension_used_datetime) AS last FROM apikeys
                        WHERE active = 1 AND agent_used_datetime IS NULL
                          AND extension_used_datetime > UTC_TIMESTAMP() - INTERVAL 30 DAY")->fetch(PDO::FETCH_ASSOC);
    return [(int)$r['n'], $r['last']];
}

/**
 * An inventory agent used this Software key. Called by the agents' endpoints once the key
 * is accepted; never throws, never slows or stops a report (before Database Verification
 * the column is missing and nothing is stamped).
 *
 * TRAP: keep this in every endpoint that accepts an apikeys key for an agent - an agent
 * key that is never stamped would keep opening the Watchtower summary.
 */
function extStampAgentUse(PDO $conn, string $key): void
{
    try {
        $conn->prepare('UPDATE apikeys SET agent_used_datetime = UTC_TIMESTAMP() WHERE ' . agentKeyWhere($conn) . ' AND active = 1')->execute(agentKeyParams($conn, $key));
    } catch (Throwable) { /* never break inventory */ }
}

/**
 * Who is this extension request from? For api/watchtower/get_dashboard_ext.php.
 *
 * Returns ['ok' => true, 'analyst_id', 'kind' => 'personal'|'legacy', 'until' => ?Y-m-d,
 * 'rate_id' => the apikeys id the old rate limit counts against, null for a personal key (counted
 * here)] or ['ok' => false, 'code' => 403,
 * 'error' => words the extension shows].
 */
function extAuthenticate(PDO $conn, string $key): array
{
    $refuse = fn(string $why) => ['ok' => false, 'code' => 403, 'error' => $why];

    if (str_starts_with($key, EXT_KEY_PREFIX)) {
        if (!extKeysReady($conn)) return $refuse('This FreeITSM needs its Database Verification run before the extension can connect.');
        $st = $conn->prepare('SELECT id, analyst_id FROM extension_keys WHERE key_hash = ? AND active = 1');
        $st->execute([hash('sha256', $key)]);
        $k = $st->fetch(PDO::FETCH_ASSOC);
        if (!$k) return $refuse('This connection has been removed. Open the extension settings and click Connect.');
        if (!extMayConnect($conn, (int)$k['analyst_id'])) return $refuse('Your FreeITSM administrator has not allowed you to use the browser extension.');
        // The per-minute limit, counted on the key's own row (api_rate_limits has a foreign key
        // to apikeys, so a personal key cannot count there). Same limit as the old keys.
        $window = gmdate('Y-m-d H:i:00');
        $conn->prepare('UPDATE extension_keys SET last_used_datetime = UTC_TIMESTAMP(),
                               rate_count = IF(rate_window = ?, rate_count + 1, 1), rate_window = ? WHERE id = ?')
             ->execute([$window, $window, (int)$k['id']]);
        $n = $conn->prepare('SELECT rate_count FROM extension_keys WHERE id = ?');
        $n->execute([(int)$k['id']]);
        $max = (int)(extSetting($conn, 'api_rate_limit_per_minute') ?? 60) ?: 60;
        if ((int)$n->fetchColumn() > $max) return ['ok' => false, 'code' => 429, 'error' => 'Rate limit exceeded. Will retry on the next poll.'];
        return ['ok' => true, 'analyst_id' => (int)$k['analyst_id'], 'kind' => 'personal', 'until' => null, 'rate_id' => null];
    }

    // An old Software key.
    $ready = extKeysReady($conn);
    $st = $conn->prepare('SELECT id, analyst_id' . ($ready ? ', agent_used_datetime' : '') . ' FROM apikeys WHERE ' . agentKeyWhere($conn) . ' AND active = 1');
    $st->execute(agentKeyParams($conn, $key));
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return $refuse('Invalid authorization key');
    // 🔴 The key must belong to an analyst who may use Watchtower NOW (October 2026): an
    // agent key with no analyst saw every company.
    $owner = (int)($row['analyst_id'] ?? 0);
    if ($owner <= 0 || !analystCanAccessModule($conn, $owner, 'watchtower')) return $refuse('Invalid authorization key');
    // TRAP: before Database Verification the columns are missing and an old key works as it
    // did - the upgrade notes ask for Verification. Once run, an agent's key is refused.
    $until = null;
    if ($ready) {
        if (!empty($row['agent_used_datetime'])) {
            return $refuse('This key belongs to an inventory agent, so it no longer opens the browser extension. Open the extension settings and click Connect to use your own.');
        }
        $until = extLegacyDeadline($conn);
        if (gmdate('Y-m-d') > $until) {
            return $refuse('Shared keys from Software -> Settings no longer open the browser extension. Open the extension settings and click Connect to use your own.');
        }
        try { $conn->prepare('UPDATE apikeys SET extension_used_datetime = UTC_TIMESTAMP() WHERE id = ?')->execute([(int)$row['id']]); } catch (Throwable) {}
    }
    return ['ok' => true, 'analyst_id' => $owner, 'kind' => 'legacy', 'until' => $until, 'rate_id' => (int)$row['id']];
}

/** One line in system_logs; a failure to log never stops the action. */
function extLog(PDO $conn, string $type, int $analystId, array $details): void
{
    try {
        $conn->prepare('INSERT INTO system_logs (log_type, analyst_id, details, created_datetime) VALUES (?, ?, ?, UTC_TIMESTAMP())')
             ->execute([$type, $analystId ?: null, json_encode($details)]);
    } catch (Throwable $e) {
        error_log('[extension_keys] could not log: ' . $e->getMessage());
    }
}
