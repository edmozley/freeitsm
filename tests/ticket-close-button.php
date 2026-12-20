<?php
/* 🔴 NEVER OVER THE WEB - see tests/README.md. Run against a TEST database: it writes
   the tickets_close_button_status_id setting and one ZZ status, and puts both back in a
   finally. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #596: the Close button on a ticket.
 *
 * The setting reader (off by default, a closed or an open status, a switched-off or
 * missing status turning the button off), and the wiring: the setting is a General
 * tab key the manifest guards, the page hands it to inbox.js, the toolbar draws the
 * button, and the button closes through assignStatus() - the dropdown's own path, so
 * the existing close rules cannot be skipped.
 *
 * Run:  FREEITSM_TEST_DATABASE=<test db> php tests/ticket-close-button.php
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/ticket_close_button.php';

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; printf("  PASS  %s\n", $what); }
    else { $fail++; printf("  FAIL  %s%s\n", $what, $detail !== '' ? " - $detail" : ''); }
}

$conn = connectToDatabase();
echo "\nThe Close button (#596)\n" . str_repeat('=', 78) . "\n";

$key = TICKET_CLOSE_BUTTON_STATUS_KEY;
$old = $conn->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?');
$old->execute([$key]);
$saved = $old->fetchColumn();
$set = function (?string $v) use ($conn, $key) {
    $conn->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$key]);
    if ($v !== null) $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)')->execute([$key, $v]);
};
$zz = null;
try {
    echo "\nThe setting:\n";
    $set(null);
    check('never saved: no button (today\'s behaviour)', ticketCloseButton($conn) === null);
    $set('');
    check('saved as Off: no button', ticketCloseButton($conn) === null);

    $closed = $conn->query("SELECT id, name FROM ticket_statuses WHERE is_closed = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $open   = $conn->query("SELECT id, name FROM ticket_statuses WHERE is_closed = 0 AND is_active = 1 ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($closed) {
        $set((string)$closed['id']);
        check('a closed status: its id, name and closed', ticketCloseButton($conn) === ['id' => (int)$closed['id'], 'name' => $closed['name'], 'is_closed' => true], json_encode(ticketCloseButton($conn)));
    }
    if ($open) {
        $set((string)$open['id']);
        check('an open status (Resolved first): allowed, not closed', (ticketCloseButton($conn)['is_closed'] ?? null) === false);
    }
    $conn->prepare("INSERT INTO ticket_statuses (name, is_closed, is_active, display_order) VALUES ('ZZQC Gone', 1, 0, 999)")->execute();
    $zz = (int)$conn->lastInsertId();
    $set((string)$zz);
    check('a switched-off status turns the button off', ticketCloseButton($conn) === null);
    $set('999999999');
    check('a status that does not exist turns the button off', ticketCloseButton($conn) === null);
    $set('nonsense');
    check('a value that is not an id turns the button off', ticketCloseButton($conn) === null);
} finally {
    $set($saved === false ? null : (string)$saved);
    if ($zz) $conn->prepare('DELETE FROM ticket_statuses WHERE id = ?')->execute([$zz]);
}

echo "\nThe wiring:\n";
$manifest = (string)file_get_contents('tickets/settings/manifest.php');
$settings = (string)file_get_contents('tickets/settings/index.php');
$page     = (string)file_get_contents('tickets/index.php');
$js       = (string)file_get_contents('assets/js/inbox.js');
check('the manifest guards the key (General settings permission)', strpos($manifest, "'tickets_close_button_status_id'") !== false);
check('the General tab loads and saves it', strpos($settings, "fillCloseButtonStatus(data.settings.tickets_close_button_status_id") !== false
      && strpos($settings, "tickets_close_button_status_id: document.getElementById('closeButtonStatus').value") !== false);
check('the tickets page hands it to the script', strpos($page, 'window.TICKET_CLOSE_BUTTON = ') !== false && strpos($page, 'id="quickCloseModal"') !== false);
check('the toolbar draws the button', strpos($js, '${buildQuickCloseButton(email)}') !== false);
$apply = substr($js, (int)strpos($js, 'async function applyQuickCloseStatus'), 900);
check('it closes through assignStatus(), so every close rule still applies', strpos($apply, 'await assignStatus();') !== false);
check('a mandatory field is saved through its panel control\'s own save', strpos($js, "resolution_code:  ['resolutionCodeSelect',  () => assignResolutionCode()]") !== false);

echo "\n" . str_repeat('-', 78) . "\n$pass passed, $fail failed\n\n";
exit($fail ? 1 : 0);
