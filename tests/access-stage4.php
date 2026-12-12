<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Access, stage 4 (Access-Module-Design).
 *
 *   - A KNOWLEDGE ARTICLE per service: saved and read back with its title; an article that does
 *     not exist is refused; the change is in the audit trail; My access links it only for a
 *     person who may read it on the portal (an internal article is never linked - the control)
 *   - PEOPLE: a person's Access section lists what they have, within the reader's companies
 *
 * ZZ fixtures (people, a team, services, articles) removed afterwards.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/access-stage4.php
 *
 * @wiki Access-Services-Developer-Guide
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/service_context.php';
require_once 'includes/services/access_portal.php';

$pass = 0; $fail = 0;
/** Prints one PASS or FAIL line and counts it. */
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 300) : '') . "\n"; }
}
/** The ServiceError message a call throws, or '' when it does not throw. */
function refused(callable $fn): string { try { $fn(); return ''; } catch (Throwable $e) { return $e->getMessage() ?: 'refused'; } }

echo "\nAccess stage 4\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes ZZ rows.\n");
if (!AccessServicesService::kbColReady($conn)) exit("Run Database Verification first.\n");

$tag = 'ZZs4' . bin2hex(random_bytes(3));
$tenant = (int)getDefaultTenantId($conn);
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$actor = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$made = ['users' => [], 'teams' => [], 'services' => [], 'articles' => []];

try {
    $person = function (string $n) use ($conn, $tag, $tenant, &$made): int {
        $conn->prepare("INSERT INTO users (email, display_name, is_active, tenant_id) VALUES (?, ?, 1, ?)")->execute(["$tag.$n@example.invalid", "$tag $n", $tenant]);
        return $made['users'][] = (int)$conn->lastInsertId();
    };
    $owner = $person('owner'); $member = $person('member');
    $conn->prepare("INSERT INTO teams (name, is_active) VALUES (?, 1)")->execute(["$tag team"]);
    $team = $made['teams'][] = (int)$conn->lastInsertId();
    $article = function (string $title, string $audience) use ($conn, $tag, $admin, $tenant, &$made): int {
        $conn->prepare("INSERT INTO knowledge_articles (title, body, author_id, is_published, audience, tenant_id, created_datetime) VALUES (?, '<p>How to</p>', ?, 1, ?, ?, UTC_TIMESTAMP())")
             ->execute(["$tag $title", $admin, $audience, $tenant]);
        return $made['articles'][] = (int)$conn->lastInsertId();
    };
    $pub = $article('Mapping the share', 'customer');
    $internal = $article('Server notes', 'internal');
    $sid = $made['services'][] = AccessServicesService::save($conn, $actor, ['name' => "$tag Share", 'tenant_id' => $tenant, 'owner_user_id' => $owner,
        'groups' => [['method' => 'manual', 'label' => "$tag group", 'manual_team_id' => $team]]]);
    $conn->prepare("INSERT INTO access_grants (service_id, user_id, state, source, granted_datetime) VALUES (?, ?, 'active', 'analyst', UTC_TIMESTAMP())")->execute([$sid, $member]);

    echo "\nA Knowledge article per service\n";
    ok('a service has no article to start with', AccessServicesService::load($conn, $actor, $sid)['knowledge_article'] === null);
    ok('an article that does not exist is refused', refused(fn() => AccessServicesService::save($conn, $actor, ['id' => $sid, 'knowledge_article_id' => 999999999])) !== '');
    AccessServicesService::save($conn, $actor, ['id' => $sid, 'knowledge_article_id' => $pub]);
    $k = AccessServicesService::load($conn, $actor, $sid)['knowledge_article'];
    ok('saved and read back with its title', ($k['id'] ?? 0) === $pub && ($k['title'] ?? '') === "$tag Mapping the share", $k);
    $aud = $conn->query("SELECT new_value FROM access_audit WHERE service_id = $sid AND field_name = 'knowledge_article' ORDER BY id DESC LIMIT 1")->fetchColumn();
    ok('the audit trail records it by title', $aud === "$tag Mapping the share", $aud);
    $mine = array_values(array_filter(AccessPortal::myAccess($conn, $member)['access'], fn($a) => $a['service_id'] === $sid))[0] ?? null;
    ok('My access links a customer article the member may read', ($mine['article_id'] ?? null) === $pub, $mine);
    AccessServicesService::save($conn, $actor, ['id' => $sid, 'knowledge_article_id' => $internal]);
    $mine = array_values(array_filter(AccessPortal::myAccess($conn, $member)['access'], fn($a) => $a['service_id'] === $sid))[0] ?? null;
    ok('CONTROL: an internal article is never linked on the portal', $mine && $mine['article_id'] === null, $mine);
    AccessServicesService::save($conn, $actor, ['id' => $sid, 'knowledge_article_id' => 0]);
    ok('clearing it leaves no article', AccessServicesService::load($conn, $actor, $sid)['knowledge_article'] === null);

    echo "\nA person's Access section in People\n";
    $rows = AccessServicesService::forPerson($conn, $member, null);
    ok('lists the service they have', count($rows) === 1 && $rows[0]['service_id'] === $sid && $rows[0]['state'] === 'active', $rows);
    ok('a reader limited to another company does not see it', AccessServicesService::forPerson($conn, $member, [$tenant + 100000]) === []);
    require_once 'includes/people.php';
    $d = personDetail($conn, $admin, $member);
    ok('the person page carries an Access section for an Access manager', ($d['sections']['access']['total'] ?? null) === 1, array_keys($d['sections'] ?? []));
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $in = fn(array $ids) => implode(',', array_map('intval', $ids ?: [0]));
    $svcs = $in($made['services']);
    $conn->exec("DELETE FROM access_audit WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_changes WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_grants WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_service_groups WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_services WHERE id IN ($svcs)");
    $conn->exec('DELETE FROM knowledge_articles WHERE id IN (' . $in($made['articles']) . ')');
    $conn->exec('DELETE FROM teams WHERE id IN (' . $in($made['teams']) . ')');
    $conn->exec('DELETE FROM users WHERE id IN (' . $in($made['users']) . ')');
}

echo "\n" . str_repeat('=', 70) . "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
