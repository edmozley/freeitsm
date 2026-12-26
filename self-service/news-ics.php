<?php
/**
 * Self-Service Portal - "Add to calendar" for an event block in a news story (wiki News-Design).
 *
 *   news-ics.php?id=STORY&block=INDEX   an .ics file, if THIS person may see the story
 *
 * Times in an event block are the wall clock the writer typed (no zone), so the file says them
 * as floating local times - the calendar shows them as written, wherever it is opened.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start(['read_and_close' => true]);
}
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/news.php';

if (empty($_SESSION['ss_user_id'])) { http_response_code(401); exit; }
$conn = connectToDatabase();
$id = (int)($_GET['id'] ?? 0);
if (!portalModuleOn('news') || !NewsService::ready($conn) || !NewsService::userCanSee($conn, (int)$_SESSION['ss_user_id'], $id)) { http_response_code(404); exit; }
$blocks = NewsService::blocks($conn, $id);
$b = $blocks[(int)($_GET['block'] ?? -1)] ?? null;
if (!$b || $b['type'] !== 'event' || empty($b['content']['date'])) { http_response_code(404); exit; }
$c = $b['content'];
$day = str_replace('-', '', $c['date']);
$esc = function (string $s): string { return preg_replace('/([,;\\\\])/', '\\\\$1', str_replace(["\r\n", "\n"], '\\n', $s)); };
$title = trim((string)($c['title'] ?? '')) !== '' ? $c['title'] : 'Event';
$lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//FreeITSM//News//EN', 'CALSCALE:GREGORIAN', 'BEGIN:VEVENT',
          'UID:news-' . $id . '-' . (int)$_GET['block'] . '@freeitsm', 'DTSTAMP:' . gmdate('Ymd\THis\Z'), 'SUMMARY:' . $esc($title)];
if (!empty($c['start'])) {
    $lines[] = 'DTSTART:' . $day . 'T' . str_replace(':', '', $c['start']) . '00';
    $lines[] = 'DTEND:' . $day . 'T' . str_replace(':', '', !empty($c['end']) ? $c['end'] : $c['start']) . '00';
} else {
    $lines[] = 'DTSTART;VALUE=DATE:' . $day;
    $lines[] = 'DTEND;VALUE=DATE:' . gmdate('Ymd', strtotime($c['date'] . ' +1 day UTC'));
}
if (!empty($c['place'])) $lines[] = 'LOCATION:' . $esc($c['place']);
$lines[] = 'END:VEVENT';
$lines[] = 'END:VCALENDAR';
header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: attachment; filename="event.ics"');
echo implode("\r\n", $lines) . "\r\n";
