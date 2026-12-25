<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The portal home page layout: Classic (as before) or Cards (PR #619, GH #604).
 *
 *   FREEITSM_TEST_URL=http://localhost/<test install> php tests/portal-home-layout.php   (a TEST install, never a real one)
 *
 * What it proves:
 *   - an install that never chose a layout gets Classic, and an unknown stored value
 *     falls back to Classic (selfServicePortalSettings);
 *   - System -> Self-service portal refuses an unknown layout, a label over 60
 *     characters and an unknown highlighted button, and stores good ones
 *     (api/system/self_service_portal.php, over HTTP as an administrator);
 *   - the dashboard API still returns up to TEN recent tickets - Cards shows six, but
 *     shortening the API would have changed Classic (the merge fix on top of #619) -
 *     and now also how many are resolved;
 *   - each layout's page draws its blocks, and every element id at most once
 *     (getElementById finds only the first).
 *
 * Writes, and removes in a finally block: one portal user "zz-home-layout@example.invalid",
 * seven tickets "ZZ home layout N", and the self_service_home_layout / _cards_* settings
 * rows (put back as they were).
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/self_service_settings.php';

$pass = 0; $fail = 0;
/**
 * Records and prints one PASS or FAIL line.
 *
 * @param string $what  what is being checked, in a few words
 * @param bool $cond  true when the check passed
 * @param string $detail  shown after a failure - the values that disagreed
 */
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}

/**
 * One HTTP call with a session file written for it (and removed).
 *
 * @param string $path  path under the install, e.g. self-service/index.php
 * @param string $session  the serialised session (PHP session format)
 * @param string $token  the CSRF token in that session
 * @param array|null $json  a JSON body to POST, or null for a GET
 */
function call(string $path, string $session, string $token, ?array $json = null): string {
    $base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
    $sid = 'zzhl' . bin2hex(random_bytes(8));
    $dir = getenv('FREEITSM_SESS_DIR') ?: rtrim((string)ini_get('session.save_path'), '/\\');
    $file = "$dir/sess_$sid";
    file_put_contents($file, $session);
    $ch = curl_init("$base/$path");
    $headers = ["Cookie: PHPSESSID=$sid", "X-CSRF-Token: $token"];
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30];
    if ($json !== null) {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = json_encode($json);
        $headers[] = 'Content-Type: application/json';
    }
    $opts[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $opts);
    $out = (string)curl_exec($ch);
    @unlink($file);
    return $out;
}

/** The ids a page uses more than once. */
function repeatedIds(string $html): array {
    preg_match_all('/\sid="([^"]+)"/', $html, $m);
    return array_keys(array_filter(array_count_values($m[1]), fn($n) => $n > 1));
}

echo "\nPortal home page layout (PR #619, GH #604)\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$db = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
echo "  database: $db\n";
if (!preg_match('/test/i', $db)) { echo "  STOP  this test adds a portal user and tickets; run it only on a test install\n"; exit(1); }
if (!getenv('FREEITSM_TEST_URL')) { echo "  SKIP  set FREEITSM_TEST_URL to the install that uses this database\n"; exit(0); }

$keys = ['self_service_home_layout', 'self_service_cards_service_label', 'self_service_cards_help_label', 'self_service_cards_primary_action'];
$in = implode(',', array_fill(0, count($keys), '?'));
$saved = $conn->prepare("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ($in)");
$saved->execute($keys);
$before = $saved->fetchAll(PDO::FETCH_KEY_PAIR);
$putBack = function () use ($conn, $keys, $in, $before): void {
    $conn->prepare("DELETE FROM system_settings WHERE setting_key IN ($in)")->execute($keys);
    $ins = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)");
    foreach ($before as $k => $v) $ins->execute([$k, $v]);
};
$setLayout = function (?string $v) use ($conn): void {
    $conn->prepare("DELETE FROM system_settings WHERE setting_key = 'self_service_home_layout'")->execute();
    if ($v !== null) $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('self_service_home_layout', ?)")->execute([$v]);
};

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$adminToken = bin2hex(random_bytes(16));
$adminSession = 'analyst_id|i:' . $admin . ';is_admin|i:1;csrf_token|s:32:"' . $adminToken . '";';

// A stored default design (System -> Portal home page) would replace the templates
// this test checks: set it aside for the run, and put it back in finally.
require_once __DIR__ . '/../includes/portal_designer.php';
$designBefore = portalDesignReady($conn) ? portalDesignLoad($conn, 0) : null;
if ($designBefore) portalDesignDelete($conn, 0);

$userId = 0;
try {
    echo "\nThe setting and its default\n";
    $setLayout(null);
    ok('no layout chosen = Classic (an install that never chose sees no change)', selfServicePortalSettings($conn, true)['home_layout'] === 'classic');
    $setLayout('sidebar-left');
    ok('an unknown stored layout falls back to Classic', selfServicePortalSettings($conn, true)['home_layout'] === 'classic');
    $setLayout(null);

    echo "\nSaving it (System -> Self-service portal, over HTTP)\n";
    $r = json_decode(call('api/system/self_service_portal.php', $adminSession, $adminToken, ['home_layout' => 'sidebar-left']), true) ?: [];
    ok('an unknown layout is refused', empty($r['success']), json_encode($r));
    $r = json_decode(call('api/system/self_service_portal.php', $adminSession, $adminToken, ['cards_service_label' => str_repeat('x', 61)]), true) ?: [];
    ok('a button label over 60 characters is refused', empty($r['success']), json_encode($r));
    $r = json_decode(call('api/system/self_service_portal.php', $adminSession, $adminToken, ['cards_primary_action' => 'both']), true) ?: [];
    ok('an unknown highlighted button is refused', empty($r['success']), json_encode($r));
    $r = json_decode(call('api/system/self_service_portal.php', $adminSession, $adminToken,
        ['home_layout' => 'cards', 'cards_service_label' => 'ZZ Order something', 'cards_primary_action' => 'help']), true) ?: [];
    $s = selfServicePortalSettings($conn, true);
    ok('Cards, a label and the highlighted button are stored', !empty($r['success']) && $s['home_layout'] === 'cards'
        && $s['cards_service_label'] === 'ZZ Order something' && $s['cards_primary_action'] === 'help', json_encode([$r, $s['home_layout'], $s['cards_service_label'], $s['cards_primary_action']]));

    echo "\nThe dashboard API (api/self-service/get_dashboard.php)\n";
    $conn->prepare("INSERT INTO users (email, display_name, is_active, created_at) VALUES ('zz-home-layout@example.invalid', 'ZZ Home Layout', 1, UTC_TIMESTAMP())")->execute();
    $userId = (int)$conn->lastInsertId();
    $open = (int)$conn->query("SELECT id FROM ticket_statuses WHERE is_closed = 0 AND is_active = 1 ORDER BY display_order, id LIMIT 1")->fetchColumn();
    $closed = (int)$conn->query("SELECT id FROM ticket_statuses WHERE is_closed = 1 AND is_active = 1 ORDER BY display_order, id LIMIT 1")->fetchColumn();
    $t = $conn->prepare("INSERT INTO tickets (ticket_number, subject, user_id, status_id, created_datetime, updated_datetime) VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())");
    for ($i = 1; $i <= 7; $i++) {
        $t->execute(['ZZHL-' . $userId . '-' . $i, "ZZ home layout $i", $userId, $i <= 2 ? $closed : $open]);
    }
    $portalToken = bin2hex(random_bytes(16));
    $portalSession = 'ss_user_id|i:' . $userId . ';ss_user_name|s:14:"ZZ Home Layout";csrf_token|s:32:"' . $portalToken . '";';
    $d = json_decode(call('api/self-service/get_dashboard.php', $portalSession, $portalToken), true) ?: [];
    $recent = $d['recent_tickets'] ?? ($d['tickets'] ?? null);
    ok('all seven recent tickets come back - not six (Classic shows up to ten)', is_array($recent) && count($recent) === 7, is_array($recent) ? (string)count($recent) : substr(json_encode($d), 0, 200));
    $summary = $d['ticket_summary'] ?? ($d['summary'] ?? []);
    ok('the summary says how many are resolved (two closed of seven)', (int)($summary['resolved'] ?? -1) === 2 && (int)($summary['total'] ?? -1) === 7, json_encode($summary));

    echo "\nThe page\n";
    $setLayout(null);
    $classic = call('self-service/index.php', $portalSession, $portalToken);
    // The page's own script names the class (classList.contains), so read the <body> tag.
    $bodyClass = function (string $html): string { return preg_match('/<body class="([^"]*)"/', $html, $m) ? $m[1] : '?'; };
    ok('Classic: no Cards class on <body>, the tickets-and-status section, no ticket overview',
        strpos($bodyClass($classic), 'ss-dashboard-cards') === false && strpos($classic, 'pd-section pd-two_one') !== false && strpos($classic, 'id="ticketOverviewBody"') === false,
        $bodyClass($classic));
    ok('Classic: every element id at most once', repeatedIds($classic) === [], implode(', ', repeatedIds($classic)));
    ok('Classic draws no sized frames (every block Automatic)', strpos($classic, 'pd-h pd-h-') === false);
    ok('with no style chosen, no style sheet and no footer (nothing new is loaded)', strpos($classic, 'portal-styles.css') === false && strpos($classic, 'pds-footer') === false && strpos($bodyClass($classic), 'pds-') === false);
    $setLayout('cards');
    $cards = call('self-service/index.php', $portalSession, $portalToken);
    ok('Cards: the Cards class on <body>, its two main-and-side sections and the ticket overview',
        strpos($bodyClass($cards), 'ss-dashboard-cards') !== false &&substr_count($cards, 'pd-section pd-two_one') === 2 && strpos($cards, 'id="ticketOverviewBody"') !== false);
    ok('Cards: every element id at most once', repeatedIds($cards) === [], implode(', ', repeatedIds($cards)));
    ok('Cards: the stored label is on the button, and Get IT help is the highlighted one',
        strpos($cards, 'ZZ Order something') !== false && (bool)preg_match('/portal-action-help is-primary/', $cards));
    foreach (['ticketsContainer', 'requestsContainer', 'articlesContainer'] as $id) {
        ok("both layouts draw #$id", strpos($classic, "id=\"$id\"") !== false && strpos($cards, "id=\"$id\"") !== false);
    }

    echo "\nA company's own design (portal designer, GH #604)\n";
    require_once __DIR__ . '/../includes/portal_designer.php';
    if (portalDesignReady($conn) && !portalDesignLoad($conn, 990003)) {
        $conn->prepare('UPDATE users SET tenant_id = 990003 WHERE id = ?')->execute([$userId]);
        $own = ['look' => 'classic', 'template' => '', 'style' => ['scheme' => 'ocean', 'corners' => 'round', 'footer' => 'plain', 'footer_text' => 'ZZ desk <b>call</b> 0123'], 'menu' => ['tickets' => ['label' => 'ZZ My calls', 'hidden' => false], 'help' => ['label' => '', 'hidden' => true]], 'sections' => [
            ['layout' => 'one_two', 'columns' => [[portalDesignWidget('status', ['height' => 'fill'])], [portalDesignWidget('tickets', ['height' => 'tall'], 'ZZ Your calls'), portalDesignWidget('welcome'), portalDesignWidget('counts', ['display' => 'tiles', 'captions' => ['1' => 'ZZ <b>reply</b>']])]]],
        ]];
        ok("the company's design is stored", portalDesignSave($conn, 990003, $own) === []);
        $mine = call('self-service/index.php', $portalSession, $portalToken);
        ok("its people see it: the layout, and the heading in the company's own words",
            strpos($mine, 'pd-section pd-one_two') !== false && strpos($mine, 'ZZ Your calls') !== false);
        ok('only the widgets it placed are drawn, in its order (status before tickets)',
            strpos($mine, 'id="statusContainer"') !== false && strpos($mine, 'id="statusContainer"') < strpos($mine, 'id="ticketsContainer"')
            && strpos($mine, 'id="articlesContainer"') === false);
        ok('every element id at most once', repeatedIds($mine) === [], implode(', ', repeatedIds($mine)));
        ok('a block set to Tall is drawn in its sized frame', strpos($mine, 'class="pd-h pd-h-tall"') !== false);
        ok('the counts as tiles: the display and its captions handed to the script, escaped',
            strpos($mine, 'data-display="tiles"') !== false && strpos($mine, 'ZZ <b>reply') === false && strpos($mine, '&lt;b&gt;') !== false);
        ok('a block set to Fill the column is drawn in its filling frame', strpos($mine, 'class="pd-h pd-h-fill"') !== false);
        $help = call('self-service/help-centre.php', $portalSession, $portalToken);
        ok("its style reaches another portal page (the Help Centre): the classes and the style sheet",
            strpos($bodyClass($help), 'pds-scheme-ocean') !== false && strpos($bodyClass($help), 'pds-corners-round') !== false && strpos($help, 'portal-styles.css') !== false, $bodyClass($help));
        ok("the menu uses the company's own name, and leaves out the hidden item",
            strpos($help, '>ZZ My calls<') !== false || preg_match('/nav-btn[^>]*>\s*ZZ My calls\s*</', $help) === 1);
        ok('the hidden item is not in the menu (Help)', strpos($help, 'href="help.php"') === false, 'help.php link still in the menu');
        ok('the footer is there, its text escaped', strpos($help, 'ZZ desk &lt;b&gt;call&lt;/b&gt; 0123') !== false && strpos($help, 'ZZ desk <b>') === false);
        $conn->prepare('UPDATE users SET tenant_id = 990004 WHERE id = ?')->execute([$userId]);
        $other = call('self-service/index.php', $portalSession, $portalToken);
        ok("someone in another company never sees it (they get the template)", strpos($other, 'ZZ Your calls') === false && strpos($other, 'pd-one_two') === false);
        portalDesignDelete($conn, 990003);
    } else {
        echo "  SKIP  the designer's tables are missing (run Database Verification), or company 990003 has a design\n";
    }
} finally {
    if ($userId) {
        $conn->prepare("DELETE FROM tickets WHERE user_id = ? AND subject LIKE 'ZZ home layout %'")->execute([$userId]);
        $conn->prepare("DELETE FROM users WHERE id = ?")->execute([$userId]);
    }
    if (function_exists('portalDesignDelete')) portalDesignDelete($conn, 990003);
    $putBack();
    if ($designBefore) portalDesignSave($conn, 0, $designBefore);
    $left = $conn->query("SELECT COUNT(*) FROM users WHERE email = 'zz-home-layout@example.invalid'")->fetchColumn()
          + $conn->query("SELECT COUNT(*) FROM tickets WHERE subject LIKE 'ZZ home layout %'")->fetchColumn();
    ok('nothing left behind', (int)$left === 0, "$left rows");
}

echo "\n" . str_repeat('=', 70) . "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
