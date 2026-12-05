<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #505 stage 2: access services changed in Active Directory, or through a workflow.
 *
 *   FREEITSM_TEST_DATABASE=<test db> FREEITSM_TEST_URL=http://localhost/<install> php tests/access-services-stage2.php
 *
 * Makes ZZ people, a ZZ Active Directory connection with ZZ groups, a ZZ workflow and
 * ZZ access services, then deletes them all again. Nothing talks to a directory: the AD
 * changes tested are the ones FreeITSM refuses before connecting (writes off, an
 * unencrypted connection, a group with no DN, a person never imported) - each must be a
 * FAILED change with the reason. The Workflow method is tested end to end: no workflow
 * listening fails at once; with one, the change waits, and the other system's report
 * through REST (POST /access-changes/{id}/result) finishes it - done or failed.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/service_context.php';
require_once __DIR__ . '/../includes/services/access_services.php';
require_once __DIR__ . '/../includes/access_ldap.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . json_encode($detail) : '') . "\n"; }
}
function refused(callable $fn): string {
    try { $fn(); return ''; } catch (ServiceError $e) { return $e->getMessage(); }
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') { echo "Set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL.\n"; exit(1); }
echo "Access services, stage 2 (GH #505)\n";
if (!AccessServicesService::formsReady($conn) || !accessLdapColumnsReady($conn)) { echo "Run Database Verification first.\n"; exit(1); }

$tag = 'ZZ505b' . bin2hex(random_bytes(3));
$tenant = (int)getDefaultTenantId($conn);
$analyst = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$actor = new ActorContext($analyst, null, 'ui', 'en', 'ZZ tester');
$made = ['users' => [], 'providers' => [], 'services' => [], 'workflows' => [], 'keys' => []];
$person = function (string $n) use ($conn, $tag, $tenant, &$made) {
    $conn->prepare("INSERT INTO users (email, display_name, is_active, tenant_id) VALUES (?, ?, 1, ?)")->execute(["$tag.$n@example.invalid", "$tag $n", $tenant]);
    return $made['users'][] = (int)$conn->lastInsertId();
};
$change = fn(int $grantId) => $conn->query("SELECT * FROM access_changes WHERE grant_id = $grantId ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$grantState = fn(int $grantId) => (string)$conn->query("SELECT state FROM access_grants WHERE id = $grantId")->fetchColumn();

try {
    $ana = $person('ana'); $ben = $person('ben'); $cat = $person('cat');
    // An AD connection - unencrypted to begin with, writes off.
    $conn->prepare("INSERT INTO auth_providers (display_name, protocol, ldap_host, ldap_port, ldap_encryption, ldap_base_dn, ldap_import_groups, ldap_write_enabled)
                    VALUES (?, 'ldap', 'ad.example.invalid', 389, 'none', 'DC=example,DC=invalid', 1, 0)")->execute(["$tag AD"]);
    $ad = $made['providers'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO directory_groups (provider_id, external_id, display_name, member_count, is_active, ldap_dn) VALUES (?, ?, ?, 0, 1, ?)")
         ->execute([$ad, bin2hex(random_bytes(16)), "$tag SG-Finance", "CN=SG-Finance,OU=Groups,DC=example,DC=invalid"]);
    $gAd = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO directory_groups (provider_id, external_id, display_name, member_count, is_active, ldap_dn) VALUES (?, ?, ?, 0, 1, NULL)")
         ->execute([$ad, bin2hex(random_bytes(16)), "$tag SG-NoDn"]);
    $gNoDn = (int)$conn->lastInsertId();
    // Ana was imported from it (her DN); Ben was not.
    $conn->prepare("INSERT INTO user_sso_identities (user_id, provider_id, subject, email, source_ref, linked_datetime) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())")
         ->execute([$ana, $ad, bin2hex(random_bytes(8)), "$tag.ana@example.invalid", "CN=$tag ana,OU=People,DC=example,DC=invalid"]);

    echo "\n- choosing the way\n";
    ok('Active Directory needs an AD group', str_contains(refused(fn() => AccessServicesService::save($conn, $actor, ['name' => "$tag x", 'tenant_id' => $tenant,
        'groups' => [['method' => 'ldap']]])), 'Active Directory group'));
    $choices = array_values(array_filter(AccessServicesService::groupChoices($conn), fn($g) => $g['id'] === $gAd));
    ok('AD groups are offered as source "ldap", with writes off', ($choices[0]['source'] ?? '') === 'ldap' && ($choices[0]['writes_on'] ?? null) === false, $choices);
    $svc = $made['services'][] = AccessServicesService::save($conn, $actor, ['name' => "$tag Finance share", 'tenant_id' => $tenant,
        'groups' => [['method' => 'ldap', 'directory_group_id' => $gAd]]]);
    $s = AccessServicesService::load($conn, $actor, $svc);
    ok('a service changed in Active Directory saves', ($s['groups'][0]['method'] ?? '') === 'ldap', $s['groups'] ?? $s);
    ok('Workflow needs a group or a name in the other system', str_contains(refused(fn() => AccessServicesService::save($conn, $actor, ['name' => "$tag y", 'tenant_id' => $tenant,
        'groups' => [['method' => 'workflow']]])), 'other system'));

    echo "\n- Active Directory: refused before connecting, with the reason\n";
    $r = AccessServicesService::grant($conn, $svc, $ana, ['source' => 'analyst', 'by_analyst_id' => $analyst]);
    $c = $change((int)$r['grant_id']);
    ok('writes off: a failed change saying where to turn them on', $c['state'] === 'failed' && str_contains((string)$c['message'], 'switched off'), $c['message'] ?? $c);
    $conn->exec("UPDATE auth_providers SET ldap_write_enabled = 1 WHERE id = $ad");
    AccessServicesService::retry($conn, $actor, (int)$c['id']);
    $c = $change((int)$r['grant_id']);
    ok('an unencrypted connection: never sent in clear text', $c['state'] === 'failed' && str_contains((string)$c['message'], 'not encrypted'), $c['message']);
    $conn->exec("UPDATE auth_providers SET ldap_encryption = 'ldaps', ldap_port = 636 WHERE id = $ad");
    $res = accessLdapChange($conn, ['provider_id' => $ad, 'display_name' => 'SG-NoDn', 'ldap_dn' => null], $ana, 'add');
    ok('a group with no DN: run the import first', !$res['ok'] && str_contains($res['message'], 'import'), $res);
    $res = accessLdapChange($conn, ['provider_id' => $ad, 'display_name' => 'SG-Finance', 'ldap_dn' => 'CN=SG-Finance,OU=Groups,DC=example,DC=invalid'], $ben, 'add');
    ok('a person never imported from it: said so', !$res['ok'] && str_contains($res['message'], 'not been imported'), $res);
    $res = accessLdapChange($conn, ['provider_id' => $ad, 'display_name' => 'SG-Finance', 'ldap_dn' => 'CN=SG-Finance,OU=Groups,DC=example,DC=invalid'], $ana, 'add');
    ok('everything in place: it tries the directory, and an unreachable one is a reason, not silence', !$res['ok'] && $res['message'] !== '', $res);

    echo "\n- Workflow: any other system\n";
    $wf = $made['services'][] = AccessServicesService::save($conn, $actor, ['name' => "$tag Okta app", 'tenant_id' => $tenant,
        'groups' => [['method' => 'workflow', 'label' => 'finance-app in Okta']]]);
    $r2 = AccessServicesService::grant($conn, $wf, $ben, ['source' => 'analyst', 'by_analyst_id' => $analyst]);
    $c2 = $change((int)$r2['grant_id']);
    ok('no workflow listening: failed at once, saying what to make', $c2['state'] === 'failed' && str_contains((string)$c2['message'], 'Access change approved'), $c2['message'] ?? $c2);
    $conn->prepare("INSERT INTO workflows (name, trigger_event, conditions, actions, is_active) VALUES (?, 'access.change_approved', '[]', '[]', 1)")->execute(["$tag send to Okta"]);
    $made['workflows'][] = (int)$conn->lastInsertId();
    AccessServicesService::retry($conn, $actor, (int)$c2['id']);
    $c2 = $change((int)$r2['grant_id']);
    ok('with one: the change waits for the other system', $c2['state'] === 'waiting' && $grantState((int)$r2['grant_id']) === 'adding', [$c2['state'], $c2['message']]);

    // The other system reports back over REST.
    $k = 'fitsm_' . bin2hex(random_bytes(24));
    $conn->prepare('INSERT INTO api_keys (name, key_prefix, key_hash, analyst_id, permissions, company_ids, created_datetime) VALUES (?, ?, ?, ?, ?, NULL, UTC_TIMESTAMP())')
         ->execute(["$tag key", substr($k, 0, 12), hash('sha256', $k), $analyst, json_encode(['access_changes' => ['update']])]);
    $made['keys'][] = (int)$conn->lastInsertId();
    $rest = function (string $path, array $body) use ($url, $k): array {
        $ch = curl_init("$url/api/v1/index.php?path=" . rawurlencode($path));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $k, 'Content-Type: application/json']]);
        $raw = (string)curl_exec($ch);
        return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($raw, true) ?: []];
    };
    [$st, $j] = $rest('/access-changes/' . (int)$c2['id'] . '/result', ['result' => 'maybe']);
    ok('REST: a result other than done / failed is refused', $st === 422, "$st " . json_encode($j));
    [$st, $j] = $rest('/access-changes/' . (int)$c2['id'] . '/result', ['result' => 'done', 'message' => 'Added in Okta']);
    ok('REST: done finishes the change and gives the access', $st === 200 && ($j['data']['grant_state'] ?? '') === 'active' && $grantState((int)$r2['grant_id']) === 'active', "$st " . json_encode($j));
    ok('...with the other system\'s words on the change', str_contains((string)$change((int)$r2['grant_id'])['message'], 'Added in Okta'));
    [$st] = $rest('/access-changes/' . (int)$c2['id'] . '/result', ['result' => 'done']);
    ok('REST: a finished change takes no second report (409)', $st === 409, $st);
    [$st] = $rest('/access-changes/' . (int)$c['id'] . '/result', ['result' => 'done']);
    ok('REST: a change made another way takes no report (409)', $st === 409, $st);

    $rm = AccessServicesService::remove($conn, (int)$r2['grant_id'], ['source' => 'analyst', 'by_analyst_id' => $analyst, 'reason' => 'ZZ test']);
    $c3 = $change((int)$r2['grant_id']);
    [$st, $j] = $rest('/access-changes/' . (int)$c3['id'] . '/result', ['result' => 'failed', 'message' => 'Okta was down']);
    ok('REST: failed shows the reason and the removal is Failed', $st === 200 && $grantState((int)$r2['grant_id']) === 'failed'
        && str_contains((string)$change((int)$r2['grant_id'])['message'], 'Okta was down'), "$st " . json_encode($j));

    echo "\n- the workflow trigger\n";
    require_once __DIR__ . '/../workflow/includes/engine.php';
    $fields = WorkflowEngine::availableFields('access.change_approved');
    ok('the trigger is listed, with the change, the person and where to report', isset(WorkflowEngine::availableTriggers()['access.change_approved'])
        && is_array($fields) && in_array('access_change.report_to', $fields, true) && in_array('person.email', $fields, true));
} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    $in = fn(array $ids) => implode(',', array_map('intval', $ids ?: [0]));
    $svcs = $in($made['services']);
    foreach (["DELETE FROM access_changes WHERE service_id IN ($svcs)", "DELETE FROM access_grants WHERE service_id IN ($svcs)",
              "DELETE FROM access_service_groups WHERE service_id IN ($svcs)", "DELETE FROM notifications WHERE entity_type = 'access_service' AND entity_id IN ($svcs)",
              "DELETE FROM access_services WHERE id IN ($svcs)", "DELETE FROM workflows WHERE id IN (" . $in($made['workflows']) . ")",
              "DELETE FROM api_keys WHERE id IN (" . $in($made['keys']) . ")"] as $sql) { try { $conn->exec($sql); } catch (Throwable $e) { echo "  (cleanup: {$e->getMessage()})\n"; } }
    try { $conn->exec("DELETE FROM workflow_runs WHERE workflow_id IN (" . $in($made['workflows']) . ")"); } catch (Throwable $e) {}
    $prov = $in($made['providers']);
    $conn->exec("DELETE FROM directory_group_members WHERE group_id IN (SELECT id FROM directory_groups WHERE provider_id IN ($prov))");
    $conn->exec("DELETE FROM directory_groups WHERE provider_id IN ($prov)");
    $conn->exec("DELETE FROM user_sso_identities WHERE provider_id IN ($prov)");
    $conn->exec("DELETE FROM auth_providers WHERE id IN ($prov)");
    $conn->exec("DELETE FROM users WHERE id IN (" . $in($made['users']) . ")");
    ok('everything it made is gone again', (int)$conn->query("SELECT COUNT(*) FROM users WHERE email LIKE '$tag.%'")->fetchColumn() === 0
        && (int)$conn->query("SELECT COUNT(*) FROM access_services WHERE name LIKE '$tag%'")->fetchColumn() === 0);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
