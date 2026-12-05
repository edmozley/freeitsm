<?php
/**
 * Active Directory / LDAP for access services (GH #505 stage 2).
 *
 * @bigtrodat's on-premises groups are all synced to Entra, and Entra refuses to change a
 * synced group - so their membership is changed where it lives, in AD, and the sync
 * carries it to Entra. Two halves:
 *
 *   IMPORT  ldapImportGroups(): the groups under the connection's group base DN that
 *           match its import filter, into directory_groups - the same table, picker and
 *           members list the Entra import fills - with each group's DN (ldap_dn), where a
 *           write goes. Members are matched to people by the DN the people import keeps
 *           (user_sso_identities.source_ref for this connection). Runs at the end of a
 *           live people import when "Import groups" is ticked.
 *   WRITE   accessLdapChange(): ldap_mod_add / ldap_mod_del of the person's DN on the
 *           group's `member` - the only change FreeITSM makes. Off until "Change group
 *           membership" is ticked on the connection. Plain ldap:// is refused: the change
 *           would cross the network unencrypted. The account needs Write Members on the
 *           groups (delegated in AD), nothing more; a separate write account can be set
 *           so the import's stays read-only.
 *
 * 🔑 "Already a member" (add) and "not a member" (remove) are SUCCESS: the group ends up as
 * asked. LDAP says so with result 20 (type or value exists) and 16 (no such attribute).
 *
 * @wiki Access-Services-Developer-Guide
 */
require_once __DIR__ . '/ldap.php';
require_once __DIR__ . '/encryption.php';

const LDAP_RESULT_VALUE_EXISTS = 20;
const LDAP_RESULT_NO_SUCH_ATTRIBUTE = 16;
const LDAP_GROUPS_MAX = 5000;

function accessLdapColumnsReady(PDO $conn): bool
{
    static $ok = [];
    $k = spl_object_id($conn);
    if (!isset($ok[$k])) {
        try { $conn->query('SELECT ldap_import_groups, ldap_write_enabled, ldap_write_bind_dn, ldap_write_bind_password FROM auth_providers LIMIT 0');
              $conn->query('SELECT ldap_dn FROM directory_groups LIMIT 0'); $ok[$k] = true; }
        catch (Throwable $e) { $ok[$k] = false; }
    }
    return $ok[$k];
}

/** Escape a value for an LDAP filter (RFC 4515). */
function accessLdapEscape(string $v): string
{
    return function_exists('ldap_escape') ? ldap_escape($v, '', LDAP_ESCAPE_FILTER) : str_replace(['\\', '*', '(', ')', "\0"], ['\5c', '\2a', '\28', '\29', '\00'], $v);
}

/**
 * Every value of a multi-valued attribute, following Active Directory's ranged
 * retrieval ("member;range=0-1499") for groups with more members than one reply holds.
 */
function accessLdapAllValues($ds, string $dn, array $entry, string $attr): array
{
    $vals = [];
    $rangeKey = null;
    foreach ($entry as $k => $v) {
        if (!is_string($k)) continue;
        if ($k === $attr && is_array($v)) { for ($i = 0; $i < ($v['count'] ?? 0); $i++) $vals[] = $v[$i]; }
        if (str_starts_with($k, "$attr;range=")) { $rangeKey = $k; for ($i = 0; $i < ($v['count'] ?? 0); $i++) $vals[] = $v[$i]; }
    }
    // More to fetch: the range ends in a number, not "*".
    for ($guard = 0; $rangeKey !== null && !str_ends_with($rangeKey, '-*') && $guard < 200; $guard++) {
        if (!preg_match('/range=\d+-(\d+)$/', $rangeKey, $m)) break;
        $from = (int)$m[1] + 1;
        $sr = @ldap_read($ds, $dn, '(objectClass=*)', ["$attr;range=$from-*"]);
        if (!$sr) break;
        $e = ldap_get_entries($ds, $sr);
        $rangeKey = null;
        foreach (($e[0] ?? []) as $k => $v) {
            if (is_string($k) && str_starts_with($k, "$attr;range=")) { $rangeKey = $k; for ($i = 0; $i < ($v['count'] ?? 0); $i++) $vals[] = $v[$i]; }
        }
    }
    return $vals;
}

/**
 * Import a connection's groups. $ds is bound (the people import's connection). Returns
 * ['groups' => n, 'added' => n, 'removed' => n, 'outside' => n, 'gone' => n].
 *
 * @param array $provider  the auth_providers row (ldap_group_base_dn, ldap_base_dn, ldap_import_group_filter)
 */
function ldapImportGroups(PDO $conn, $ds, array $provider, bool $preview = false): array
{
    $pid = (int)$provider['id'];
    $sum = ['groups' => 0, 'added' => 0, 'removed' => 0, 'outside' => 0, 'gone' => 0];
    $base = trim((string)($provider['ldap_group_base_dn'] ?? '')) ?: trim((string)($provider['ldap_base_dn'] ?? ''));
    if ($base === '') throw new RuntimeException('Set a base DN (or a group base DN) before importing groups.');
    $filter = trim((string)($provider['ldap_import_group_filter'] ?? '')) ?: '(objectClass=group)';
    $guidAttr = strtolower(trim((string)($provider['ldap_attr_guid'] ?? '')) ?: 'objectguid');
    $sr = @ldap_search($ds, $base, $filter, ['cn', 'description', 'mail', 'member', $guidAttr], 0, LDAP_GROUPS_MAX);
    if ($sr === false) throw new RuntimeException('The group search failed: ' . ldap_error($ds));
    $entries = ldap_get_entries($ds, $sr);

    // People this connection imported: their DN (lower case) -> user id.
    $dnToUser = [];
    $s = $conn->prepare("SELECT LOWER(source_ref) AS dn, user_id FROM user_sso_identities WHERE provider_id = ? AND source_ref IS NOT NULL");
    $s->execute([$pid]);
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) $dnToUser[$r['dn']] ??= (int)$r['user_id'];

    $seen = [];
    for ($i = 0; $i < ($entries['count'] ?? 0); $i++) {
        $e = $entries[$i];
        $dn = (string)$e['dn'];
        $guidRaw = (string)($e[$guidAttr][0] ?? '');
        $ext = $guidRaw !== '' ? ldapStringifyId($guidRaw) : strtolower($dn);   // stable across renames when there is a GUID
        $name = (string)($e['cn'][0] ?? '') ?: $dn;
        $sum['groups']++;
        $want = [];
        foreach (accessLdapAllValues($ds, $dn, $e, 'member') as $m) {
            $uid = $dnToUser[strtolower($m)] ?? 0;
            if ($uid > 0) $want[$uid] = true; else $sum['outside']++;
        }
        $s = $conn->prepare("SELECT id FROM directory_groups WHERE provider_id = ? AND external_id = ?");
        $s->execute([$pid, $ext]);
        $gid = (int)($s->fetchColumn() ?: 0);
        $have = [];
        if ($gid) {
            $s = $conn->prepare("SELECT user_id FROM directory_group_members WHERE group_id = ?");
            $s->execute([$gid]);
            foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $u) $have[(int)$u] = true;
        }
        $add = array_keys(array_diff_key($want, $have));
        $del = array_keys(array_diff_key($have, $want));
        $sum['added'] += count($add); $sum['removed'] += count($del);
        if ($preview) { if ($gid) $seen[] = $gid; continue; }
        $vals = [mb_substr($name, 0, 255), mb_substr((string)($e['description'][0] ?? ''), 0, 1000) ?: null, ($e['mail'][0] ?? '') ?: null, count($want), mb_substr($dn, 0, 1000)];
        if ($gid) {
            $conn->prepare("UPDATE directory_groups SET display_name = ?, description = ?, mail = ?, member_count = ?, ldap_dn = ?, group_kind = 'security',
                                   is_active = 1, last_seen_in_source = UTC_TIMESTAMP(), updated_datetime = UTC_TIMESTAMP() WHERE id = ?")
                 ->execute(array_merge($vals, [$gid]));
        } else {
            $conn->prepare("INSERT INTO directory_groups (display_name, description, mail, member_count, ldap_dn, group_kind, provider_id, external_id,
                                   is_active, last_seen_in_source, created_datetime, updated_datetime)
                            VALUES (?, ?, ?, ?, ?, 'security', ?, ?, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())")
                 ->execute(array_merge($vals, [$pid, $ext]));
            $gid = (int)$conn->lastInsertId();
        }
        if ($add) {
            $ins = $conn->prepare("INSERT IGNORE INTO directory_group_members (group_id, user_id, created_datetime) VALUES (?, ?, UTC_TIMESTAMP())");
            foreach ($add as $u) $ins->execute([$gid, $u]);
        }
        if ($del) {
            $conn->prepare("DELETE FROM directory_group_members WHERE group_id = ? AND user_id IN (" . implode(',', array_fill(0, count($del), '?')) . ")")
                 ->execute(array_merge([$gid], $del));
        }
        $seen[] = $gid;
    }
    // Groups not found this time: kept (an access service may name one), switched off.
    if (!$preview) {
        $sql = "UPDATE directory_groups SET is_active = 0, updated_datetime = UTC_TIMESTAMP() WHERE provider_id = ? AND is_active = 1"
             . ($seen ? ' AND id NOT IN (' . implode(',', array_map('intval', $seen)) . ')' : '');
        $s = $conn->prepare($sql);
        $s->execute([$pid]);
        $sum['gone'] = $s->rowCount();
    }
    return $sum;
}

/**
 * Add a person to, or take them out of, an Active Directory group.
 *
 * @param array $group  the directory_groups row (provider_id, display_name, ldap_dn)
 * @param string $action  'add' | 'remove'
 * @return array{ok:bool, status:?int, response:?string, message:string}
 */
function accessLdapChange(PDO $conn, array $group, int $userId, string $action): array
{
    $fail = fn(string $msg, ?int $code = null, ?string $resp = null) => ['ok' => false, 'status' => $code, 'response' => $resp, 'message' => $msg];
    $name = (string)($group['display_name'] ?? 'the group');
    $st = $conn->prepare('SELECT * FROM auth_providers WHERE id = ?');
    $st->execute([(int)$group['provider_id']]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p || ($p['protocol'] ?? '') !== 'ldap') return $fail("The Active Directory connection $name came from no longer exists.");
    $conn_name = (string)($p['display_name'] ?? 'Active Directory');
    if (empty($p['ldap_write_enabled'])) {
        return $fail("Changing group membership is switched off for the \"$conn_name\" connection. Turn it on under System -> Authentication -> (the connection) -> Directory writes.");
    }
    if (!in_array($p['ldap_encryption'] ?? '', ['ldaps', 'starttls'], true)) {
        return $fail("The \"$conn_name\" connection is not encrypted, and FreeITSM does not send directory changes in clear text. Use LDAPS or StartTLS on the connection.");
    }
    $groupDn = trim((string)($group['ldap_dn'] ?? ''));
    if ($groupDn === '') return $fail("FreeITSM does not know where $name is in the directory yet. Run the connection's import with Import groups ticked.");
    $st = $conn->prepare('SELECT source_ref FROM user_sso_identities WHERE provider_id = ? AND user_id = ? AND source_ref IS NOT NULL ORDER BY id DESC LIMIT 1');
    $st->execute([(int)$p['id'], $userId]);
    $userDn = trim((string)$st->fetchColumn());
    if ($userDn === '') {
        return $fail("This person has not been imported from the \"$conn_name\" connection, so FreeITSM does not know their place in the directory. Include them in its people import, or add them by hand.");
    }
    // The write account if one is set, else the service account.
    $bind = $p;
    if (trim((string)($p['ldap_write_bind_dn'] ?? '')) !== '') {
        $bind['ldap_bind_dn'] = $p['ldap_write_bind_dn'];
        $bind['ldap_bind_password'] = decryptValue((string)($p['ldap_write_bind_password'] ?? ''));
    } else {
        $bind['ldap_bind_password'] = decryptValue((string)($p['ldap_bind_password'] ?? ''));
    }
    try {
        $ds = ldapOpen($p);
        ldapBindService($ds, $bind);
    } catch (Throwable $e) {
        return $fail('Could not connect to the directory: ' . $e->getMessage());
    }
    $ok = $action === 'add' ? @ldap_mod_add($ds, $groupDn, ['member' => [$userDn]]) : @ldap_mod_del($ds, $groupDn, ['member' => [$userDn]]);
    $errno = ldap_errno($ds);
    $err = ldap_error($ds);
    @ldap_unbind($ds);
    if ($ok) return ['ok' => true, 'status' => 0, 'response' => null, 'message' => $action === 'add' ? 'Added.' : 'Removed.'];
    if ($action === 'add' && $errno === LDAP_RESULT_VALUE_EXISTS) return ['ok' => true, 'status' => $errno, 'response' => $err, 'message' => 'Already a member.'];
    if ($action === 'remove' && $errno === LDAP_RESULT_NO_SUCH_ATTRIBUTE) return ['ok' => true, 'status' => $errno, 'response' => $err, 'message' => 'Already not a member.'];
    if ($errno === 50) return $fail("The directory refused ($err). Give the account Write Members on $name (or the OU that holds it).", $errno, $err);
    if ($errno === 32) return $fail("$name is no longer at $groupDn ($err). Run the import again.", $errno, $err);
    return $fail("The directory said $errno: $err", $errno, $err);
}
