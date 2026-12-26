<?php
/**
 * Self-Service Portal - the News RSS feed (wiki News-Design, stage 1).
 *
 *   news-rss.php?key=SECRET   RSS 2.0: the live stories that are for everyone
 *
 * TRAP: a feed reader cannot sign in, so this answers WITHOUT a portal session. That is why:
 *   - it is off until someone switches it on in News -> Settings -> General, and the address
 *     carries a secret key (changing it there stops every old address) - else a plain 404;
 *   - it lists only stories for EVERYONE - never one aimed at a company or a group;
 *   - each item is the title, the summary and a link to the story on the portal (which asks
 *     the reader to sign in) - never the story's blocks or pictures.
 * Item links never carry the key, so they can use the public address (publicAbsoluteUrl()).
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/i18n.php';   // t(): the feed's title, in the install's language
require_once __DIR__ . '/../includes/public_url.php';
require_once __DIR__ . '/../includes/services/news.php';

$conn = connectToDatabase();
if (!portalModuleOn('news') || !NewsService::ready($conn) || !NewsService::rssKeyOk($conn, (string)($_GET['key'] ?? ''))) {
    http_response_code(404);
    exit;
}

$x = function ($s) { return htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8'); };
$date = function ($utc) { return $utc ? gmdate('D, d M Y H:i:s', strtotime($utc . ' UTC')) . ' +0000' : null; };
$stories = NewsService::rssStories($conn, 30);
$list = publicAbsoluteUrl($conn, 'self-service/news.php');

header('Content-Type: application/rss+xml; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=300');   // never a shared cache: a changed key must stop working
echo '<?xml version="1.0" encoding="UTF-8"?>', "\n";
echo '<rss version="2.0"><channel>', "\n";
echo '<title>', $x(t('news.portal.title') . ' - ' . t('self-service.portal')), '</title>', "\n";
echo '<link>', $x($list), '</link>', "\n";
echo '<description>', $x(t('news.portal.rss_description')), '</description>', "\n";
if ($stories && ($d = $date($stories[0]['went_live_utc']))) echo '<lastBuildDate>', $d, '</lastBuildDate>', "\n";
foreach ($stories as $s) {
    $link = publicAbsoluteUrl($conn, 'self-service/news.php?id=' . $s['id']);
    echo '<item><title>', $x($s['title']), '</title><link>', $x($link), '</link><guid isPermaLink="false">news-', $s['id'], '</guid>';
    if ($s['summary'] !== null && $s['summary'] !== '') echo '<description>', $x($s['summary']), '</description>';
    if ($s['topic'] !== null && $s['topic'] !== '') echo '<category>', $x($s['topic']), '</category>';
    if ($d = $date($s['went_live_utc'])) echo '<pubDate>', $d, '</pubDate>';
    echo '</item>', "\n";
}
echo '</channel></rss>', "\n";
