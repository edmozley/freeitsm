<?php
/**
 * Changing Entra group membership, for access services (GH #505).
 *
 * The import (entra_sync.php) only ever READS the directory, with User.Read.All and
 * GroupMember.Read.All. Adding and removing members needs GroupMember.ReadWrite.All,
 * which lets an app change almost any group in the tenant - so it lives on its OWN
 * app registration, set under System -> Authentication -> (the Entra connection) ->
 * Directory writes, and is off until an administrator turns it on. If either secret
 * ever leaked, the other is not the one at risk.
 *
 * FreeITSM only ever writes to groups chosen on an access service. Nothing here takes
 * a group from a request or a person: the caller passes a directory_groups row it
 * looked up from the service.
 *
 * Two Graph calls:
 *   add     POST   /groups/{group}/members/$ref   {"@odata.id": ".../directoryObjects/{user}"}
 *   remove  DELETE /groups/{group}/members/{user}/$ref
 *
 * 🔑 "Already a member" (add) and "not a member" (remove) are SUCCESS: the group ends
 * up as asked, which is all a grant needs. Graph says so with a 400 / 404 whose text
 * we recognise.
 *
 * 🔴 THE IDENTITY TRAP (entra_sync.php): the person's object id is
 * user_sso_identities.source_ref for THIS provider - never `subject`, which is a
 * pairwise sign-in id Graph has never heard of.
 */

require_once __DIR__ . '/entra_sync.php';   // entraTenantId(), entraHosts(), entraToken(), EntraGraphError

/** The Graph application permissions that let an app change group membership. */
const ACCESS_ENTRA_WRITE_ROLES = ['GroupMember.ReadWrite.All', 'Group.ReadWrite.All', 'Directory.ReadWrite.All'];

/**
 * Has Database Verification added the write columns to auth_providers yet?
 */
function accessEntraWriteColumnsReady(PDO $conn): bool
{
    static $ok = null;
    if ($ok === null) {
        try { $conn->query('SELECT graph_write_enabled, graph_write_client_id, graph_write_client_secret FROM auth_providers LIMIT 0'); $ok = true; }
        catch (Throwable $e) { $ok = false; }
    }
    return $ok;
}

/**
 * The write app's credentials for a provider, decrypted - or a RuntimeException with
 * the sentence an administrator needs.
 *
 * @param array $provider  the auth_providers row AS STORED
 */
function accessEntraWriteConfig(array $provider): array
{
    if (empty($provider['graph_write_enabled'])) {
        throw new RuntimeException('Changing group membership is switched off for the "' . ($provider['display_name'] ?? 'Entra')
            . '" connection. Turn it on under System -> Authentication -> Directory writes.');
    }
    $tenant = entraTenantId($provider);
    if ($tenant === '') throw new RuntimeException('No Entra tenant id on the "' . ($provider['display_name'] ?? 'Entra') . '" connection.');
    $clientId = trim((string)($provider['graph_write_client_id'] ?? ''));
    $enc = (string)($provider['graph_write_client_secret'] ?? '');
    $secret = $enc !== '' ? (string)decryptValue($enc) : '';
    if ($clientId === '' || $secret === '') {
        throw new RuntimeException('Directory writes need their own app registration: give its client id and secret under System -> Authentication -> Directory writes.');
    }
    $hosts = entraHosts($provider);
    return ['tenant' => $tenant, 'client_id' => $clientId, 'secret' => $secret,
            'login' => $hosts['login'], 'graph' => 'https://' . $hosts['graph'] . '/v1.0'];
}

/**
 * The application permissions a token carries (its `roles` claim). The token is
 * Microsoft's, fetched over TLS a moment ago - this only reads it, never trusts it
 * for anything but telling the administrator what was granted.
 */
function accessEntraTokenRoles(string $token): array
{
    $parts = explode('.', $token);
    if (count($parts) < 2) return [];
    $json = json_decode((string)base64_decode(strtr($parts[1], '-_', '+/') . str_repeat('=', (4 - strlen($parts[1]) % 4) % 4)), true);
    return is_array($json['roles'] ?? null) ? array_values(array_map('strval', $json['roles'])) : [];
}

/**
 * Test the write app without changing anything: ask for a token and read which
 * permissions it carries.
 *
 * @return array{ok:bool, message:string, roles:string[]}
 */
function accessEntraWriteTest(array $provider): array
{
    $cfg = accessEntraWriteConfig($provider + ['graph_write_enabled' => 1]);
    $roles = accessEntraTokenRoles(entraToken($cfg));
    $ok = (bool)array_intersect(ACCESS_ENTRA_WRITE_ROLES, $roles);
    return [
        'ok' => $ok,
        'roles' => $roles,
        'message' => $ok
            ? 'Signed in, and the app may change group membership.'
            : ($roles
                ? 'Signed in, but the app may not change group membership. It has: ' . implode(', ', $roles)
                  . '. Give it the Microsoft Graph APPLICATION permission GroupMember.ReadWrite.All and press "Grant admin consent".'
                : 'Signed in, but the app has no application permissions at all. Give it the Microsoft Graph APPLICATION permission '
                  . 'GroupMember.ReadWrite.All and press "Grant admin consent".'),
    ];
}

/**
 * One Graph write. Retries 429/5xx honouring Retry-After, like entraGet().
 *
 * @return array{status:int, body:string}
 */
function accessEntraSend(array $cfg, string $method, string $path, ?array $body = null): array
{
    $url = $cfg['graph'] . $path;
    for ($attempt = 1; $attempt <= 4; $attempt++) {
        $ch = curl_init($url);
        $headers = ['Authorization: Bearer ' . entraToken($cfg), 'Accept: application/json'];
        $opts = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_SLASHES);
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);
        sslApplyCurl($ch);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $hdrLen = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $err = curl_error($ch);
        if ($raw === false) {
            if ($attempt === 4) return ['status' => 0, 'body' => 'Could not reach Microsoft Graph: ' . $err];
            sleep(min(8, 2 ** $attempt));
            continue;
        }
        $hdr = substr($raw, 0, $hdrLen);
        $out = substr($raw, $hdrLen);
        if (($code === 429 || $code >= 500) && $attempt < 4) {
            $wait = preg_match('/^Retry-After:\s*(\d+)/im', $hdr, $m) ? (int)$m[1] : 2 ** $attempt;
            sleep(max(1, min(30, $wait)));
            continue;
        }
        return ['status' => $code, 'body' => $out];
    }
    return ['status' => 0, 'body' => 'Microsoft Graph could not be reached.'];
}

/**
 * Add a person to, or take them out of, an Entra group.
 *
 * @param array $group  the directory_groups row (provider_id, external_id, display_name, on_prem_synced, role_assignable)
 * @param string $action  'add' | 'remove'
 * @return array{ok:bool, status:?int, response:?string, message:string}
 */
function accessEntraChange(PDO $conn, array $group, int $userId, string $action): array
{
    $fail = fn(string $msg, ?int $status = null, ?string $resp = null) => ['ok' => false, 'status' => $status, 'response' => $resp, 'message' => $msg];
    $name = (string)($group['display_name'] ?? 'the group');
    if (!empty($group['on_prem_synced'])) {
        return $fail("$name is synced from on-premises Active Directory, so Entra cannot change it. Change it in Active Directory, or choose another way for this group on the access service.");
    }
    if (!empty($group['role_assignable'])) {
        return $fail("$name can be assigned Entra roles, and FreeITSM does not change the membership of such groups.");
    }
    $st = $conn->prepare('SELECT * FROM auth_providers WHERE id = ?');
    $st->execute([(int)$group['provider_id']]);
    $provider = $st->fetch(PDO::FETCH_ASSOC);
    if (!$provider) return $fail("The directory connection $name came from no longer exists.");

    $st = $conn->prepare('SELECT source_ref FROM user_sso_identities WHERE provider_id = ? AND user_id = ? AND source_ref IS NOT NULL ORDER BY id DESC LIMIT 1');
    $st->execute([(int)$provider['id'], $userId]);
    $oid = strtolower(trim((string)$st->fetchColumn()));
    if (!entraIsGuid($oid)) {
        return $fail('This person has not been imported from the "' . ($provider['display_name'] ?? 'Entra') . '" connection, so FreeITSM does not know their Entra object id. '
            . 'Include them in its people import, or add them by hand.');
    }
    $gid = strtolower(trim((string)$group['external_id']));
    try {
        $cfg = accessEntraWriteConfig($provider);
        $res = $action === 'add'
            ? accessEntraSend($cfg, 'POST', '/groups/' . rawurlencode($gid) . '/members/$ref',
                              ['@odata.id' => $cfg['graph'] . '/directoryObjects/' . $oid])
            : accessEntraSend($cfg, 'DELETE', '/groups/' . rawurlencode($gid) . '/members/' . rawurlencode($oid) . '/$ref');
    } catch (RuntimeException $e) {
        return $fail($e->getMessage());
    }
    $code = $res['status'];
    $text = (string)(json_decode($res['body'], true)['error']['message'] ?? trim($res['body']));
    $resp = mb_substr($res['body'], 0, 4000);
    if ($code === 204 || $code === 200) return ['ok' => true, 'status' => $code, 'response' => null, 'message' => $action === 'add' ? 'Added.' : 'Removed.'];
    // The group already is as asked.
    if ($action === 'add' && $code === 400 && stripos($text, 'already exist') !== false) {
        return ['ok' => true, 'status' => $code, 'response' => $resp, 'message' => 'Already a member.'];
    }
    // A 404 naming the GROUP means the group has gone - a failure. Naming anything else
    // (the member reference) means they were not in it.
    if ($action === 'remove' && $code === 404 && stripos($text, 'does not exist') !== false && stripos($text, $gid) === false) {
        return ['ok' => true, 'status' => $code, 'response' => $resp, 'message' => 'Already not a member.'];
    }
    if ($code === 403) {
        return $fail('Microsoft refused (' . $text . '). Give the directory-writes app registration the Microsoft Graph APPLICATION permission GroupMember.ReadWrite.All and press "Grant admin consent".', $code, $resp);
    }
    if ($code === 0) return $fail($text ?: 'Microsoft Graph could not be reached.', null, null);
    return $fail('Microsoft Graph said HTTP ' . $code . ': ' . $text, $code, $resp);
}
