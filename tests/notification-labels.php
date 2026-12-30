<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Every notification type has an English bell line (common.notifications.event.<type>)
 * and a Preferences label (common.notifications.pref.<type>). A missing one shows the raw
 * key - Preferences listed "common.notifications.pref.ticket.team_assigned".
 *
 * No database.
 *   php tests/notification-labels.php
 */

$root = dirname(__DIR__);
require_once "$root/config.php";
require_once "$root/includes/functions.php";
require_once "$root/includes/i18n.php";
require_once "$root/includes/services/notifications.php";

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nNotification labels\n" . str_repeat('=', 72) . "\n";
I18n::setLocale('en');
$types = NotificationsService::types();
ok('control: there are notification types to check', count($types) > 10, (string)count($types));
foreach (array_keys($types) as $type) {
    foreach (['event', 'pref'] as $kind) {
        $key = "common.notifications.$kind.$type";
        $text = t($key);
        ok("$kind label for $type", $text !== $key && $text !== '', $text);
    }
}
ok('control: a type that does not exist has no label', t('common.notifications.pref.zz.nothing') === 'common.notifications.pref.zz.nothing');

// GH #365: the same gap in another language reads the same way - a bare name in the
// bell, which looked like the wrong assignee. The complete languages (the ones the
// i18n gate holds at 100%) must have their own line for every type, not English.
echo "\nIn the complete languages\n" . str_repeat('=', 72) . "\n";
foreach (['da', 'de', 'el', 'es', 'fr', 'id', 'pl', 'uk'] as $locale) {
    $strings = include "$root/lang/$locale/common.php";
    $missing = [];
    foreach (array_keys($types) as $type) {
        [$group, $name] = explode('.', $type, 2);
        foreach (['event', 'pref'] as $kind) {
            if (!isset($strings['notifications'][$kind][$group][$name])) $missing[] = "$kind.$type";
        }
    }
    ok("$locale has both labels for every type", !$missing, implode(', ', $missing));
}

// A scheduled job and a second recipient must not pick up the first reader's locale.
require_once "$root/includes/notifications_router.php";
require_once "$root/includes/knowledge/review_reminders.php";
require_once "$root/includes/watchtower_extension_cards.php";
require_once "$root/includes/api_security.php";
require_once "$root/includes/storage/notify.php";

I18n::setLocale('de');
$one = knowledgeReviewReminderText(['due' => 1, 'overdue' => 0, 'unowned' => 0], 0, 'en');
ok('a single article due today', $one['title'] === '1 Knowledge article is due for review'
    && $one['body'] === '1 due today. Open Knowledge - Review to see them.');
$many = knowledgeReviewReminderText(['due' => 2, 'overdue' => 1, 'unowned' => 1], 7, 'en');
ok('the counts survive the aggregate', $many['title'] === '3 Knowledge articles are due for review'
    && $many['body'] === '1 overdue, 2 due within 7 days, 1 with no owner. Open Knowledge - Review to see them.');
ok('a named approval step', NotificationsService::stepText('en', ['position' => 1, 'count' => 2, 'name' => 'ZZ'], true)
    === 'Reminder. Step 1 of 2: ZZ');
ok('an old approval without steps', NotificationsService::stepText('en', null, false) === '');
$domain = ['domain' => ['id' => 1, 'name' => 'zz.example'], 'days_remaining' => -2];
ok('certificate expiry', notificationsEntityFor('domain.ssl_expiring', $domain, 'domain')['title']
    === 'zz.example - certificate expired 2 day(s) ago');
ok('a routine renewal stays silent', notificationsEntityFor('domain.certificate_issued', $domain, 'domain') === null);
$project = ['project' => ['id' => 1, 'code' => 'ZZ', 'name' => 'ZZ'], 'change_request' => [
    'status' => 'approved', 'reference' => 'CR-1', 'title' => 'ZZ approved',
]];
$decision = notificationsEntityFor('project.change_decided', $project, 'project', 'de');
ok('localise the status, leave the title alone', $decision['title'] === 'ZZ: CR-1 ' . t('projects.control.status_approved') . ' - ZZ approved');
ok('a second recipient gets the same event in English', notificationsEntityFor('project.tasks_overdue',
    $project + ['count' => 1], 'project', 'en')['title'] === 'ZZ: 1 task is overdue');
ok('rendering for another language leaves the session alone', I18n::getLocale() === 'de');
$task = ['event_type' => 'task.status_changed', 'actor_name' => 'ZZ'];
ok('Watchtower shows a sentence for structured task data',
    wtExtBellBody($task + ['body' => '{"to":"ZZ Done"}']) === t('common.notifications.event.task.status_changed', ['actor' => 'ZZ', 'to' => 'ZZ Done']));
ok('Watchtower handles older rows without a destination',
    wtExtBellBody($task + ['body' => 'ZZ']) === t('common.notifications.event.task.status_changed_plain', ['actor' => 'ZZ']));
ok('other details remain user text', wtExtBellBody(['event_type' => 'reply_template.suggested', 'body' => 'ZZ note']) === 'ZZ note');
[$subject, $body] = apiSecurityAlertText('en', 'refusals', ['name' => 'ZZ', 'ip' => '192.0.2.1', 'n' => 8, 'limit' => 10], 'refusals_limit');
ok('an API alert retains its limit', $subject === 'API key refused again and again' && str_ends_with($body, 'It will be switched off at 10.'));
[$subject, $body] = storageAlertText('en', 'partial_move', ['from' => 'ZZ', 'outcome' => 'finished_kept_old_copies', 'count' => 2]);
ok('the storage alert distinguishes a partial move', $body === 'Moving Files from ZZ: the old copies were kept. Files still to copy: 2.');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
