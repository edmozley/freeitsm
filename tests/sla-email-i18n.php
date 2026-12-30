<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// No database or outbound mail. Run with php tests/sla-email-i18n.php.
require_once __DIR__ . '/../includes/sla_email.php';

function slaEmailCheck(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}

$addresses = ['A@example.test', 'shared@example.test', 'external@example.test', 'bad@example.test'];
$groups = sla_group_by_language($addresses, [
    ['email' => 'a@example.test', 'preference_value' => 'de'],
    ['email' => 'shared@example.test', 'preference_value' => 'de'],
    ['email' => 'shared@example.test', 'preference_value' => 'fr'],
    ['email' => 'bad@example.test', 'preference_value' => 'unknown'],
    ['email' => 'extra@example.test', 'preference_value' => 'de'],
]);
slaEmailCheck($groups === ['de' => [$addresses[0]], 'en' => array_slice($addresses, 1)], 'Recipients or languages changed');

$merge = [
    'ticket_reference' => 'T-42', 'ticket_subject' => '<b>Test & review</b>',
    'analyst_name' => '', 'ticket_priority' => 'High', 'department_name' => 'R&D',
    'requester_name' => 'Example', 'created_date' => '2026-01-01',
];
$state = ['priority' => ['name' => 'High']];
I18n::setLocale('fr');
foreach (['response', 'resolution'] as $type) {
    foreach (['breach', 'warning'] as $trigger) {
        $breach = $trigger === 'breach';
        $state[$type] = ['target_minutes' => 60, 'elapsed_minutes' => $breach ? 65 : 55, 'remaining_minutes' => $breach ? -5 : 5];
        [$subject, $body] = sla_build_breach_email($merge, $state, $type, $trigger, 'en');
        $expected = '[SLA ' . strtoupper($trigger) . '] T-42 — High ' . ucfirst($type) . ' SLA '
            . ($breach ? 'breached' : 'approaching breach');
        slaEmailCheck($subject === $expected, 'Incorrect subject for ' . $type . ' ' . $trigger);
        foreach (['&lt;b&gt;Test &amp; review&lt;/b&gt;', 'R&amp;D', '<em>Unassigned</em>', 'Target 1h',
                  $breach ? 'Over by 5m' : '5m remaining', $breach ? '<strong>breached</strong>' : '<strong>approaching breach</strong>'] as $part) {
            slaEmailCheck(strpos($body, $part) !== false, 'Missing ' . $part);
        }
        slaEmailCheck(!preg_match('/(?:common|tickets)\.|\{[^}]+\}/', $body), 'Unresolved label or placeholder');
    }
}
[, $body] = sla_build_breach_email($merge, $state, 'response', 'warning', 'de');
slaEmailCheck(strpos($body, I18n::tFor('de', 'common.preview.priority')) !== false, 'Recipient language ignored');
slaEmailCheck(I18n::getLocale() === 'fr', 'Caller language changed');
echo "SLA recipient grouping, subjects, HTML and locale isolation passed.\n";
