<?php
/**
 * The channel self-test's fake sender is the right shape for every channel type (GH #444).
 *
 *   php tests/messaging-self-test-sender.php
 *
 * A channel's "Inbound handling" self-test pushes a made-up message through the real
 * ingest. Ingest first runs the sender through normaliseChannelIdentifier(), which has
 * a rule per channel type - and the self-test used to send a phone-number-shaped
 * sender to everything but Telegram, so Teams (and Slack, and Mattermost) failed with
 * "Inbound message has no usable sender identifier" though real messages worked.
 *
 * The control: the old phone-shaped sender is refused by the Teams, Slack and
 * Mattermost rules. Needs no database.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/includes/messaging/messaging.php';

$pass = 0; $fail = 0;
function ok(bool $c, string $what, string $detail = '') { global $pass, $fail; if ($c) { $pass++; echo "  ok   $what\n"; } else { $fail++; echo "  FAIL $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; } }

foreach (['whatsapp', 'telegram', 'teams', 'slack', 'mattermost'] as $type) {
    $a = messagingSelfTestSender($type);
    $b = messagingSelfTestSender($type);
    $n = normaliseChannelIdentifier($a, $type);
    ok($n !== '', "$type: the fake sender passes the $type rule ($a)");
    ok($a !== $b, "$type: a new one each run, so each self-test opens its own ticket");
}

echo "\nThe control\n";
$old = '+99999' . str_pad((string) random_int(0, 9999999), 7, '0', STR_PAD_LEFT);
foreach (['teams', 'slack', 'mattermost'] as $type) {
    ok(normaliseChannelIdentifier($old, $type) === '', "the old phone-shaped sender is refused by the $type rule (what the self-test reported)");
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
